<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Service\Account\PasswordAttemptGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Compteur d'échecs du mot de passe actuel (`account_password_failures`, 20 par 24 h, clé = utilisateur), partagé par
 * les pages « profil » et « mot de passe » (ADR 0009, audit), et séquence de groupes de validation (audit B1).
 *
 * Le limiteur par page (5 par 15 min) se déclencherait avant 20 échecs : le compteur est donc pré-consommé par le
 * service `PasswordAttemptGuard`. Les clés contiennent l'UUID de l'utilisateur, neuf à chaque test : aucune
 * réinitialisation n'est nécessaire (voir `CompteTestTrait`).
 */
final class AccountEchecsMotDePasseTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    private const int LIMITE = 20;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function motsDePasseActuelsVides(): iterable
    {
        yield 'fr' => ['fr', 'Le mot de passe actuel est obligatoire.', 'pour changer l\'adresse email'];
        yield 'en' => ['en', 'The current password is required.', 'to change the email address'];
        yield 'es' => ['es', 'La contraseña actual es obligatoria.', 'para cambiar la dirección'];
        yield 'nl' => ['nl', 'Het huidige wachtwoord is verplicht.', 'om het e-mailadres te wijzigen'];
    }

    private function garde(): PasswordAttemptGuard
    {
        return static::getContainer()->get(PasswordAttemptGuard::class);
    }

    private function restants(User $user): int
    {
        return $this->garde()->status($user)->getRemainingTokens();
    }

    private function epuiser(User $user, int $nombre = self::LIMITE): void
    {
        for ($i = 0; $i < $nombre; ++$i) {
            $this->garde()->registerFailure($user);
        }
    }

    private function soumettreMotDePasse(KernelBrowser $client, string $actuel, string $nouveau, string $langue = 'fr'): void
    {
        $client->request('GET', $this->chemin('app_account_password', $langue));
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form([
            'password_change_form[currentPassword]' => $actuel,
            'password_change_form[newPassword][first]' => $nouveau,
            'password_change_form[newPassword][second]' => $nouveau,
        ]);
        $client->submit($formulaire);
    }

    /** @param array<string, string> $valeurs */
    private function soumettreProfil(KernelBrowser $client, array $valeurs): void
    {
        $client->request('GET', '/fr/compte/profil');
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form();
        foreach ($valeurs as $nom => $valeur) {
            $formulaire['profile_form['.$nom.']'] = $valeur;
        }
        $client->submit($formulaire);
    }

    public function testLeCompteurDEchecsEstInitialementPlein(): void
    {
        static::bootKernel();
        $user = $this->creerUtilisateur();

        self::assertSame(self::LIMITE, $this->restants($user), 'Aucun échec enregistré : 20 essais restent disponibles.');
        self::assertFalse($this->garde()->isLocked($user));
    }

    public function testUnMauvaisMotDePasseActuelSurLaPageMotDePasseConsommeUnEssai(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreMotDePasse($client, 'pas-le-bon', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::LIMITE - 1, $this->restants($user), 'Un échec réel consomme exactement un essai.');
    }

    public function testUnMauvaisMotDePasseActuelSurLaPageProfilConsommeUnEssai(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => 'pas-le-bon']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::LIMITE - 1, $this->restants($user));
    }

    public function testLeCompteurEstPartageEntreLesDeuxPages(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => 'faux-1']);
        $this->soumettreMotDePasse($client, 'faux-2', $this->nouveauMotDePasse());
        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => 'faux-3']);

        self::assertSame(self::LIMITE - 3, $this->restants($user), 'Les échecs des deux pages s\'additionnent.');
    }

    public function testUnPostValideNeConsommeAucunEssai(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => UserFactory::DEMO_PASSWORD]);
        self::assertResponseRedirects('/fr/compte');
        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());
        self::assertResponseRedirects('/fr/compte');

        self::assertSame(self::LIMITE, $this->restants($user), 'Les soumissions valides ne comptent pas comme des échecs.');
    }

    public function testUneErreurSurUnAutreChampNeConsommeAucunEssai(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        // Bon mot de passe actuel, nouveau mot de passe trop court puis confirmation différente.
        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, 'Court1!');
        self::assertResponseStatusCodeSame(422);
        $client->request('GET', '/fr/compte/profil');
        $this->soumettreProfil($client, ['firstName' => '', 'email' => $this->courriel('nouveau'), 'currentPassword' => UserFactory::DEMO_PASSWORD]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(self::LIMITE, $this->restants($user), 'Seul un mot de passe actuel erroné est un échec.');
    }

    public function testUnMotDePasseActuelVideNeConsommeAucunEssai(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreMotDePasse($client, '', $this->nouveauMotDePasse());
        self::assertResponseStatusCodeSame(422);
        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => '']);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(self::LIMITE, $this->restants($user));
    }

    public function testUnChangementDePrenomAvecUnMauvaisMotDePasseNeLeVerifiePasEtNeConsommeRien(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);

        $this->soumettreProfil($client, ['firstName' => 'Élodie', 'currentPassword' => 'pas-le-bon']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame(self::LIMITE, $this->restants($user), 'Sans changement d\'email, le mot de passe n\'est pas évalué.');
    }

    public function testAvecUnEssaiRestantLeBonMotDePasseEstEncoreEvalueEtAccepte(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = $this->creerUtilisateur($email);
        $client->loginUser($user);
        $this->epuiser($user, self::LIMITE - 1);
        self::assertFalse($this->garde()->isLocked($user));

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseRedirects('/fr/compte');
        self::assertTrue($this->motDePasseValide($email, $this->nouveauMotDePasse()));
    }

    public function testLeVingtiemeEchecVerrouilleLeCompteur(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);
        $this->epuiser($user, self::LIMITE - 1);

        $this->soumettreMotDePasse($client, 'pas-le-bon', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422, 'Le dernier essai est encore évalué (et rejeté).');
        self::assertTrue($this->garde()->isLocked($user));
        self::assertSame(0, $this->restants($user));
    }

    public function testCompteurEpuiseLaPageMotDePasseRefuseEn429MemeAvecLeBonMotDePasse(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = $this->creerUtilisateur($email);
        $client->loginUser($user);
        $this->epuiser($user);
        $hash = $this->recharger($email)->getPassword();

        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSame($hash, $this->recharger($email)->getPassword(), 'Aucune écriture : le bon mot de passe n\'est plus évalué.');
        self::assertTrue($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD));
        self::assertEmailCount(0);
    }

    public function testCompteurEpuiseLaPageProfilRefuseEn429MemeAvecLeBonMotDePasse(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = $this->creerUtilisateur($email);
        $client->loginUser($user);
        $this->epuiser($user);

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertNotNull($this->recharger($email), 'L\'email n\'a pas changé.');
        self::assertEmailCount(0);
    }

    public function testCompteurEpuiseUnSimpleChangementDePrenomEstAussiRefuse(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = $this->creerUtilisateur($email);
        $client->loginUser($user);
        $this->epuiser($user);

        $this->soumettreProfil($client, ['firstName' => 'Pirate']);

        self::assertResponseStatusCodeSame(429, 'Le verrou porte sur tous les POST des deux pages.');
        self::assertSame('Camille', $this->recharger($email)->getFirstName());
    }

    public function testCompteurEpuiseLesPagesRestentConsultablesEnGet(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);
        $this->epuiser($user);

        $client->request('GET', '/fr/compte/profil');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/fr/compte/mot-de-passe');
        self::assertResponseIsSuccessful();
    }

    public function testUnPostRefuseParLeVerrouNeConsommePlusDEssaiNiDeJetonDePage(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        $client->loginUser($user);
        $this->epuiser($user);

        for ($i = 0; $i < 3; ++$i) {
            $this->soumettreMotDePasse($client, 'pas-le-bon', $this->nouveauMotDePasse());
            self::assertResponseStatusCodeSame(429);
        }

        self::assertSame(0, $this->restants($user));
    }

    public function testUnAutreUtilisateurNEstPasAffecteParLeVerrou(): void
    {
        $client = $this->creerClient();
        $verrouille = $this->creerUtilisateur();
        $client->loginUser($verrouille);
        $this->epuiser($verrouille);
        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());
        self::assertResponseStatusCodeSame(429);

        $email = $this->courriel();
        $libre = $this->creerUtilisateur($email);
        $client->loginUser($libre);
        $this->soumettreMotDePasse($client, UserFactory::DEMO_PASSWORD, $this->nouveauMotDePasse());

        self::assertResponseRedirects('/fr/compte');
        self::assertTrue($this->motDePasseValide($email, $this->nouveauMotDePasse()));
        self::assertSame(self::LIMITE, $this->restants($libre));
    }

    public function testLesEchecsDUnUtilisateurNeConsommentPasLeCompteurDUnAutre(): void
    {
        static::bootKernel();
        $a = $this->creerUtilisateur();
        $b = $this->creerUtilisateur();

        $this->epuiser($a, 5);

        self::assertSame(self::LIMITE - 5, $this->restants($a));
        self::assertSame(self::LIMITE, $this->restants($b));
    }

    /** Audit B1 : un mot de passe actuel faux n'indique jamais si le nouveau est identique à l'actuel. */
    public function testMauvaisMotDePasseActuelEtNouveauEgalAuVraiActuelDonneUneSeuleErreur(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email, 'plainPassword' => $this->nouveauMotDePasse()]);
        $client->loginUser($user);

        $this->soumettreMotDePasse($client, 'pas-le-bon-mot-de-passe', $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        $corps = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Le mot de passe actuel est incorrect.', $corps);
        self::assertStringNotContainsString('doit être différent', $corps, 'Aucun oracle sur le vrai mot de passe actuel.');
        self::assertSame(1, substr_count($corps, 'est incorrect'));
        self::assertSelectorNotExists('#password_change_form_newPassword_first[aria-invalid="true"]');
        self::assertTrue($this->motDePasseValide($email, $this->nouveauMotDePasse()));
    }

    public function testBonMotDePasseActuelEtNouveauIdentiqueDonneUneSeuleErreurDifferent(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel(), 'plainPassword' => $this->nouveauMotDePasse()]);
        $client->loginUser($user);

        $this->soumettreMotDePasse($client, $this->nouveauMotDePasse(), $this->nouveauMotDePasse());

        self::assertResponseStatusCodeSame(422);
        $corps = (string) $client->getResponse()->getContent();
        self::assertSame(1, substr_count($corps, 'Le nouveau mot de passe doit être différent du mot de passe actuel.'));
        self::assertStringNotContainsString('Le mot de passe actuel est incorrect.', $corps);
        self::assertSame(self::LIMITE, $this->restants($user), 'Le bon mot de passe actuel n\'est pas un échec.');
    }

    #[DataProvider('motsDePasseActuelsVides')]
    public function testUnMotDePasseActuelVideAfficheLeMessageGeneriqueSansMentionDeLEmail(string $langue, string $message, string $mentionEmail): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $this->soumettreMotDePasse($client, '', $this->nouveauMotDePasse(), $langue);

        self::assertResponseStatusCodeSame(422);
        $corps = html_entity_decode((string) $client->getResponse()->getContent());
        self::assertStringContainsString($message, $corps);
        self::assertStringNotContainsString($mentionEmail, $corps, 'Le message de la page profil ne doit pas apparaître ici.');
        self::assertSelectorExists('#password_change_form_currentPassword[aria-invalid="true"]');
    }
}
