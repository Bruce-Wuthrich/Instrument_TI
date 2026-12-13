<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Page « Changer mon mot de passe » (ADR 0009) : mot de passe actuel, robustesse, différence avec l'actuel,
 * effets (hash, email d'information, demandes de réinitialisation), CSRF, accessibilité.
 */
final class AccountPasswordTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sujetsDeLEmail(): iterable
    {
        yield 'fr' => ['fr', 'Votre mot de passe a été modifié'];
        yield 'en' => ['en', 'Your password has been changed'];
        yield 'es' => ['es', 'Su contraseña ha sido modificada'];
        yield 'nl' => ['nl', 'Uw wachtwoord is gewijzigd'];
    }

    private function soumettreMotDePasse(KernelBrowser $client, ?string $actuel, ?string $nouveau, ?string $confirmation = null, string $langue = 'fr', array $supplement = []): void
    {
        $client->request('GET', $this->chemin('app_account_password', $langue));
        self::assertResponseIsSuccessful();
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form();
        $formulaire['password_change_form[currentPassword]'] = $actuel ?? '';
        $formulaire['password_change_form[newPassword][first]'] = $nouveau ?? '';
        $formulaire['password_change_form[newPassword][second]'] = $confirmation ?? $nouveau ?? '';
        foreach ($supplement as $nom => $valeur) {
            $formulaire['password_change_form['.$nom.']'] = $valeur;
        }
        $client->submit($formulaire);
    }

    public function testLeMotDePasseActuelManquantRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $hash = $this->recharger($email)->getPassword();

        $this->soumettreMotDePasse($client, '', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#password_change_form_currentPassword[aria-invalid="true"]');
        self::assertSame($hash, $this->recharger($email)->getPassword());
        self::assertEmailCount(0);
    }

    public function testUnMauvaisMotDePasseActuelRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $hash = $this->recharger($email)->getPassword();

        $this->soumettreMotDePasse($client, 'pas-le-bon', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le mot de passe actuel est incorrect.');
        self::assertSelectorExists('#password_change_form_currentPassword[aria-invalid="true"]');
        self::assertSame($hash, $this->recharger($email)->getPassword());
        self::assertEmailCount(0);
    }

    public function testUnNouveauMotDePasseIdentiqueALActuelRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        // « password » est trop court : on part d'un mot de passe actuel solide pour isoler la règle « différent ».
        $user = $this->recharger($email);
        $user->setPassword(static::getContainer()->get('security.user_password_hasher')->hashPassword($user, $this->nouveauMotDePasse()));
        static::getContainer()->get('doctrine')->getManager()->flush();
        $client->loginUser($this->recharger($email));
        $hash = $this->recharger($email)->getPassword();

        $this->soumettreMotDePasse($client, $this->nouveauMotDePasse(), $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le nouveau mot de passe doit être différent du mot de passe actuel.');
        self::assertSame($hash, $this->recharger($email)->getPassword(), 'Le hash n\'a pas changé.');
        self::assertTrue($this->motDePasseValide($email, $this->nouveauMotDePasse()));
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function nouveauxMotsDePasseInvalides(): iterable
    {
        yield 'trop court' => ['Court1!', null, 'Le mot de passe doit contenir au moins 10 caractères.'];
        yield 'trop faible' => ['aaaaaaaaaaaa', null, 'trop faible'];
        yield 'confirmation différente' => ['Violoncelle-Stradivari-1707!', 'Autre-Mot-De-Passe-Solide-99!', 'Les deux mots de passe ne sont pas identiques.'];
        yield 'vide' => ['', null, 'Le mot de passe est obligatoire.'];
    }

    #[DataProvider('nouveauxMotsDePasseInvalides')]
    public function testUnNouveauMotDePasseInvalideRendEn422(string $nouveau, ?string $confirmation, string $message): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $nouveau, $confirmation);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', $message);
        self::assertSelectorExists('#password_change_form_newPassword_first[aria-invalid="true"]');
        self::assertTrue($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD), 'Le mot de passe n\'a pas changé.');
        self::assertEmailCount(0);
    }

    public function testChangementReussiMetAJourLeHashEtLesConnexions(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        $this->seConnecter($client, $email);
        $hash = $this->recharger($email)->getPassword();

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseRedirects('/fr/compte');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Votre mot de passe a été modifié.');
        self::assertNotSame($hash, $this->recharger($email)->getPassword());
        self::assertTrue($this->motDePasseValide($email, $this->nouveauMotDePasse()));
        self::assertFalse($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD));

        $autre = $this->creerClient();
        $this->seConnecter($autre, $email, UserFactory::DEMO_PASSWORD);
        $autre->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion', null, 'L\'ancien mot de passe est refusé à la connexion.');
        $this->seConnecter($autre, $email, $this->nouveauMotDePasse());
        $autre->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('Le nouveau mot de passe est accepté.');
    }

    #[DataProvider('sujetsDeLEmail')]
    public function testUnEmailDInformationEstEnvoyeDansLaLangueDeLaRequete(string $langue, string $sujet): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse(), null, $langue);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame($sujet, $message->getSubject());
        self::assertSame($email, $message->getTo()[0]->getAddress());
        self::assertStringNotContainsString($this->nouveauMotDePasse(), (string) $message->getHtmlBody(), 'Le mot de passe n\'est jamais dans l\'email.');
    }

    public function testLesDemandesDeReinitialisationDuCompteSontSupprimees(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $autreUtilisateur = $this->creerUtilisateur();
        $helper = static::getContainer()->get(ResetPasswordHelperInterface::class);
        $helper->generateResetToken($user);
        $helper->generateResetToken($autreUtilisateur);
        $client->loginUser($user);

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseRedirects('/fr/compte');
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation(), 'Seules les demandes de ce compte sont supprimées.');
    }

    public function testUnJetonCsrfInvalideNeModifieRien(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse(), null, 'fr', ['_token' => 'jeton-invalide']);

        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD));
        self::assertEmailCount(0);
    }

    public function testLesChampsInjectesSontIgnoresEtUnAutreUtilisateurNEstPasModifie(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $autre = $this->creerUtilisateur();

        $client->request('GET', '/fr/compte/mot-de-passe');
        $valeurs = $client->getCrawler()->filter('section.auth-card form')->form([
            'password_change_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
            'password_change_form[newPassword][first]' => $this->nouveauMotDePasse(),
            'password_change_form[newPassword][second]' => $this->nouveauMotDePasse(),
        ])->getPhpValues();
        $valeurs['password_change_form']['roles'] = ['ROLE_ADMIN'];
        $valeurs['password_change_form']['email'] = 'pirate@test.fr';
        $valeurs['id'] = $autre->getId()->toRfc4122();
        $client->request('POST', '/fr/compte/mot-de-passe', $valeurs, [], $this->origine());

        self::assertResponseStatusCodeSame(422, 'Un champ supplémentaire invalide le formulaire.');
        self::assertSame(['ROLE_USER'], $this->recharger($email)->getRoles());
        self::assertTrue($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD));
        self::assertTrue($this->motDePasseValide($autre->getEmail(), UserFactory::DEMO_PASSWORD));
    }

    public function testUnSeulUtilisateurEstModifieLeConnecte(): void
    {
        $client = $this->creerClient();
        $moi = $this->creerUtilisateur();
        $autre = $this->creerUtilisateur();
        $client->loginUser($moi);

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseRedirects('/fr/compte');
        self::assertTrue($this->motDePasseValide($moi->getEmail(), $this->nouveauMotDePasse()));
        self::assertTrue($this->motDePasseValide($autre->getEmail(), UserFactory::DEMO_PASSWORD));
    }

    public function testAttributsDAccessibiliteDeLaPageMotDePasse(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $client->request('GET', '/fr/compte/mot-de-passe');

        self::assertSelectorExists('#password_change_form_currentPassword[autocomplete="current-password"]');
        self::assertSelectorExists('#password_change_form_newPassword_first[autocomplete="new-password"]');
        self::assertSelectorExists('#password_change_form_newPassword_second[autocomplete="new-password"]');
        self::assertSelectorExists('#password_change_form_newPassword_first[aria-describedby="password_change_form_newPassword_first_help"]');
        self::assertSelectorTextContains('#password_change_form_newPassword_first_help', 'Au moins 10 caractères');
        self::assertSelectorNotExists('[aria-invalid="true"]');
        self::assertSelectorExists('a[href="/fr/compte"]');
        self::assertSelectorNotExists('section.auth-card script', 'Pas de JavaScript inline (CSP).');
        self::assertInputValueSame('password_change_form[currentPassword]', '', 'Un mot de passe n\'est jamais réaffiché.');
    }

    public function testLesChampsNeReaffichentJamaisLesMotsDePasseSaisis(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $this->soumettreMotDePasse($client, 'pas-le-bon', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString($this->nouveauMotDePasse(), (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('pas-le-bon', (string) $client->getResponse()->getContent());
    }
}
