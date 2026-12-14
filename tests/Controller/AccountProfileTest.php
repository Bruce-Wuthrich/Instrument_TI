<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Page « Modifier mon profil » (ADR 0009) : accès, validation, changement d'email (mot de passe actuel, normalisation,
 * unicité, avis à l'ancienne adresse), prénom / nom seuls, champs injectés, accessibilité.
 * Sessions, mot de passe et limiteur sont dans les autres fichiers `Account*Test`.
 */
final class AccountProfileTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function pagesParLangue(): iterable
    {
        yield 'fr' => ['fr', '/fr/compte/profil', '/fr/compte/mot-de-passe', 'Modifier mon profil', 'Changer mon mot de passe'];
        yield 'en' => ['en', '/en/account/profile', '/en/account/password', 'Edit my profile', 'Change my password'];
        yield 'es' => ['es', '/es/cuenta/perfil', '/es/cuenta/contrasena', 'Modificar mi perfil', 'Cambiar mi contraseña'];
        yield 'nl' => ['nl', '/nl/account/profiel', '/nl/account/wachtwoord', 'Mijn profiel wijzigen', 'Mijn wachtwoord wijzigen'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sujetsDeLAvis(): iterable
    {
        yield 'fr' => ['fr', 'Votre adresse email a été modifiée', 'écrivez-nous immédiatement à support@instruments.test'];
        yield 'en' => ['en', 'Your email address has been changed', 'If this was not you'];
        yield 'es' => ['es', 'Su dirección de correo electrónico ha sido modificada', 'Si no ha sido usted'];
        yield 'nl' => ['nl', 'Uw e-mailadres is gewijzigd', 'Was u dit niet'];
    }

    /** Ouvre la page profil et soumet le formulaire avec les valeurs données (clés sans le préfixe `profile_form`). */
    private function soumettreProfil(KernelBrowser $client, array $valeurs, string $langue = 'fr'): void
    {
        $client->request('GET', $this->chemin('app_account_profile', $langue));
        self::assertResponseIsSuccessful();
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form();
        foreach ($valeurs as $nom => $valeur) {
            $formulaire['profile_form['.$nom.']'] = $valeur;
        }
        $client->submit($formulaire);
    }

    // ----------------------------------------------------------------- Accès

    #[DataProvider('pagesParLangue')]
    public function testUnAnonymeEstRedirigeVersLaConnexionPourLesDeuxPages(string $langue, string $profil, string $motDePasse, string $titreProfil, string $titreMotDePasse): void
    {
        $client = $this->creerClient();

        foreach ([$profil, $motDePasse] as $chemin) {
            $client->request('GET', $chemin);
            self::assertResponseRedirects($this->chemin('app_login', $langue), null, 'Anonyme : '.$chemin.' doit rediriger vers la connexion.');
        }
        $client->request('POST', $profil);
        self::assertResponseStatusCodeSame(302, 'Un POST anonyme ne doit rien traiter.');
    }

    #[DataProvider('pagesParLangue')]
    public function testLesPagesRepondentEn200ConnecteDansChaqueLangueAvecUnSeulH1(string $langue, string $profil, string $motDePasse, string $titreProfil, string $titreMotDePasse): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $client->request('GET', $profil);
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorCount(1, 'h1');
        self::assertSelectorTextSame('h1', $titreProfil);
        self::assertSelectorTextContains('title', $titreProfil);
        self::assertSelectorExists('html[lang="'.$langue.'"]');

        $client->request('GET', $motDePasse);
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorCount(1, 'h1');
        self::assertSelectorTextSame('h1', $titreMotDePasse);
        self::assertSelectorTextContains('title', $titreMotDePasse);
    }

    #[DataProvider('pagesParLangue')]
    public function testLaPageCompteContientLesLiensVersLesDeuxPages(string $langue, string $profil, string $motDePasse, string $titreProfil, string $titreMotDePasse): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $client->request('GET', '/'.$langue.'/'.['fr' => 'compte', 'en' => 'account', 'es' => 'cuenta', 'nl' => 'account'][$langue]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="'.$profil.'"]');
        self::assertSelectorExists('a[href="'.$motDePasse.'"]');
        self::assertSelectorTextContains('a[href="'.$profil.'"]', $titreProfil);
        self::assertSelectorTextContains('a[href="'.$motDePasse.'"]', $titreMotDePasse);
    }

    public function testLeFormulaireEstPrerempliEtSansMotDePasse(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $client->request('GET', '/fr/compte/profil');

        self::assertInputValueSame('profile_form[firstName]', 'Camille');
        self::assertInputValueSame('profile_form[lastName]', 'Dupont');
        self::assertInputValueSame('profile_form[email]', $email);
        self::assertInputValueSame('profile_form[currentPassword]', '');
    }

    // ---------------------------------------------------- Prénom et nom seuls

    public function testPrenomEtNomSeulsSansMotDePasseActuelReussissent(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        $this->seConnecter($client, $email);
        $client->request('GET', '/fr/compte/profil');
        $sessionAvant = $this->identifiantDeSession($client);

        $this->soumettreProfil($client, ['firstName' => 'Élodie', 'lastName' => 'Martin']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame($sessionAvant, $this->identifiantDeSession($client), 'Prénom / nom : la session n\'est pas migrée.');
        self::assertEmailCount(0, null, 'Aucun avis pour un simple changement de prénom / nom.');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Votre profil a été mis à jour.');
        self::assertSelectorTextContains('section.panel strong', 'Élodie Martin');
        $user = $this->recharger($email);
        self::assertSame('Élodie', $user->getFirstName());
        self::assertSame('Martin', $user->getLastName());
        self::assertSame($email, $user->getEmail());
    }

    public function testPrenomEtNomSontRognesAvantEnregistrement(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['firstName' => '  Élodie  ', 'lastName' => ' Martin ']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame('Élodie', $this->recharger($email)->getFirstName());
        self::assertSame('Martin', $this->recharger($email)->getLastName());
    }

    public function testUnNomTropLongRend422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['lastName' => str_repeat('a', 101)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le nom ne peut pas dépasser 100 caractères.');
        self::assertSame('Dupont', $this->recharger($email)->getLastName());
    }

    /**
     * BUG DE PRODUCTION (non corrigé ici) : une valeur vide est transmise par le formulaire sous forme de `null`
     * à une propriété `string` non nullable de `ProfileData` → `InvalidTypeException`, réponse 500 au lieu de 422.
     */
    public function testPrenomOuNomVideRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['firstName' => '', 'lastName' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le prénom est obligatoire.');
        self::assertSelectorTextContains('body', 'Le nom est obligatoire.');
        self::assertSame('Camille', $this->recharger($email)->getFirstName());
    }

    public function testAucuneModificationAfficheUnFlashInfoSansEcriture(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $versionAvant = $this->recharger($email)->getPassword();

        $this->soumettreProfil($client, []);

        self::assertResponseRedirects('/fr/compte');
        self::assertEmailCount(0);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-info', 'Aucune modification à enregistrer.');
        self::assertSelectorNotExists('.flash-success');
        self::assertSame($versionAvant, $this->recharger($email)->getPassword());
    }

    public function testUnChangementDeCasseSeuleDeLEmailNEstPasUnChangement(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        // Aucun mot de passe actuel fourni : il n'est pas exigé, l'email normalisé est identique.
        $this->soumettreProfil($client, ['email' => mb_strtoupper($email)]);

        self::assertResponseRedirects('/fr/compte');
        self::assertEmailCount(0);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-info', 'Aucune modification à enregistrer.');
        self::assertSame($email, $this->recharger($email)->getEmail());
    }

    // ---------------------------------------------------- Changement d'email

    public function testChangerLEmailSansMotDePasseActuelRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le mot de passe actuel est obligatoire pour changer l\'adresse email.');
        self::assertSelectorExists('#profile_form_currentPassword[aria-invalid="true"]');
        self::assertNotNull($this->recharger($email), 'L\'email n\'a pas changé.');
        self::assertEmailCount(0);
    }

    public function testChangerLEmailAvecUnMauvaisMotDePasseRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => 'pas-le-bon']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le mot de passe actuel est incorrect.');
        self::assertNotNull($this->recharger($email));
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function emailsInvalides(): iterable
    {
        yield 'sans arobase' => ['pas-un-email', 'validation'];
        yield 'trop long' => [str_repeat('a', 175).'@test.fr', 'L\'email ne peut pas dépasser 180 caractères.'];
    }

    /** BUG DE PRODUCTION (non corrigé ici) : email vide → `null` sur une propriété `string` → 500 au lieu de 422. */
    public function testUnEmailVideRendEn422(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['email' => '', 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'L\'email est obligatoire.');
        self::assertNotNull($this->recharger($email));
    }

    #[DataProvider('emailsInvalides')]
    public function testUnEmailInvalideVideOuTropLongRendEn422(string $saisie, string $messageAttendu): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['email' => $saisie, 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#profile_form_email[aria-invalid="true"]');
        if ('validation' !== $messageAttendu) {
            self::assertSelectorTextContains('body', $messageAttendu);
        }
        self::assertNotNull($this->recharger($email), 'L\'email n\'a pas changé.');
    }

    public function testUnEmailPrisParUnAutreCompteRendEn422MemeAvecUneCasseDifferente(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $autre = $this->courriel('autre');
        $this->creerUtilisateur($autre);

        $this->soumettreProfil($client, ['email' => mb_strtoupper($autre), 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Un compte existe déjà avec cet email.');
        self::assertSelectorExists('#profile_form_email[aria-invalid="true"]');
        self::assertNotNull($this->recharger($email));
        self::assertSame($autre, $this->recharger($autre)->getEmail());
        self::assertEmailCount(0);
    }

    #[DataProvider('langues')]
    public function testUnEmailPrisAfficheUnMessageTraduit(string $langue): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());
        $autre = $this->courriel('autre');
        $this->creerUtilisateur($autre);

        $this->soumettreProfil($client, ['email' => $autre, 'currentPassword' => UserFactory::DEMO_PASSWORD], $langue);

        self::assertResponseStatusCodeSame(422);
        $attendu = ['fr' => 'Un compte existe déjà avec cet email.', 'en' => 'An account already exists with this email.', 'es' => 'Ya existe una cuenta con este correo electrónico.', 'nl' => 'Er bestaat al een account met dit e-mailadres.'][$langue];
        self::assertSelectorTextContains('body', $attendu);
    }

    public function testChangementDEmailReussiEnregistreLEmailNormalise(): void
    {
        $client = $this->creerClient();
        $ancien = $this->courriel('ancien');
        $user = $this->creerUtilisateur($ancien);
        $client->loginUser($user);
        $nouveau = $this->courriel('nouveau');

        $this->soumettreProfil($client, ['email' => '  '.mb_strtoupper($nouveau).' ', 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseRedirects('/fr/compte');
        self::assertNull($this->recharger($ancien));
        self::assertSame($nouveau, $this->recharger($nouveau)?->getEmail(), 'L\'email est enregistré en minuscules, sans espaces.');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Votre profil a été mis à jour.');
    }

    public function testChangementDEmailEnvoieUnAvisALAncienneAdresseSansLaNouvelle(): void
    {
        $client = $this->creerClient();
        $ancien = $this->courriel('ancien');
        $client->loginUser($this->creerUtilisateur($ancien));
        $nouveau = $this->courriel('nouveau');

        $this->soumettreProfil($client, ['email' => $nouveau, 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame($ancien, $message->getTo()[0]->getAddress(), 'L\'avis part vers l\'ANCIENNE adresse.');
        $corps = (string) $message->getHtmlBody();
        self::assertStringNotContainsString($nouveau, $corps, 'La nouvelle adresse n\'apparaît pas dans l\'avis.');
        self::assertStringNotContainsString($nouveau, (string) $message->getTextBody());
        self::assertStringNotContainsString('href=', $corps, 'Aucun lien d\'action dans l\'avis.');
    }

    #[DataProvider('sujetsDeLAvis')]
    public function testLAvisEstDansLaLangueDeLaRequete(string $langue, string $sujet, string $extraitDuCorps): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => UserFactory::DEMO_PASSWORD], $langue);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame($sujet, $message->getSubject());
        self::assertStringContainsString('lang="'.$langue.'"', (string) $message->getHtmlBody());
        self::assertStringContainsString($extraitDuCorps, (string) $message->getHtmlBody());
    }

    public function testChangementDEmailSupprimeLesDemandesDeReinitialisationDuCompte(): void
    {
        $client = $this->creerClient();
        $ancien = $this->courriel('ancien');
        $user = $this->creerUtilisateur($ancien);
        $autreUtilisateur = $this->creerUtilisateur();
        $helper = static::getContainer()->get(ResetPasswordHelperInterface::class);
        $helper->generateResetToken($user);
        $helper->generateResetToken($autreUtilisateur);
        self::assertSame(2, $this->nombreDeDemandesDeReinitialisation());
        $client->loginUser($user);

        $this->soumettreProfil($client, ['email' => $this->courriel('nouveau'), 'currentPassword' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation(), 'Seules les demandes du compte modifié sont supprimées.');
    }

    public function testPrenomEtNomSeulsConserventLesDemandesDeReinitialisation(): void
    {
        $client = $this->creerClient();
        $user = $this->creerUtilisateur();
        static::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);
        $client->loginUser($user);

        $this->soumettreProfil($client, ['firstName' => 'Nouveau']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation());
    }

    public function testApresUnChangementDEmailOnSeConnecteAvecLeNouveauSeulement(): void
    {
        $client = $this->creerClient();
        $ancien = $this->courriel('ancien');
        $nouveau = $this->courriel('nouveau');
        $this->creerUtilisateur($ancien);
        $this->seConnecter($client, $ancien);
        $this->soumettreProfil($client, ['email' => $nouveau, 'currentPassword' => UserFactory::DEMO_PASSWORD]);
        self::assertResponseRedirects('/fr/compte');

        $autre = $this->creerClient();
        $this->seConnecter($autre, $ancien);
        self::assertSelectorExists('.flash-error, [role="alert"], .form-error, body', 'Page de connexion réaffichée.');
        $autre->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion', null, 'L\'ancien email ne permet plus de se connecter.');

        $this->seConnecter($autre, $nouveau);
        $autre->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('Le nouvel email permet de se connecter.');
    }

    // ------------------------------------------------- Course à l'écriture

    public function testUneInsertionConcurrenteApresLaValidationRendEn422SansCasserLaPageNiLaSession(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        $this->seConnecter($client, $email);
        $pris = $this->courriel('course');
        // Même noyau (donc même EntityManager) pour tous les appels qui suivent : l'écouteur ci-dessous doit survivre.
        $client->disableReboot();
        $client->request('GET', '/fr/compte/profil');
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form([
            'profile_form[email]' => $pris,
            'profile_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
        ]);

        // Un autre compte prend l'adresse juste avant l'écriture (après la validation, qui n'a rien vu).
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $ecouteur = new class {
            public bool $fait = false;
            public string $email = '';

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->fait) {
                    return;
                }
                $this->fait = true;
                $args->getObjectManager()->getConnection()->insert('`user`', [
                    'id' => Uuid::v7()->toBinary(),
                    'email' => $this->email,
                    'roles' => '[]',
                    'password' => 'hash',
                    'first_name' => 'Concurrent',
                    'last_name' => 'Compte',
                    'created_at' => '2026-12-13 10:00:00',
                ]);
            }
        };
        $ecouteur->email = $pris;
        $em->getEventManager()->addEventListener(Events::onFlush, $ecouteur);

        $client->submit($formulaire);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Un compte existe déjà avec cet email.');
        self::assertSelectorExists('#profile_form_email[aria-invalid="true"]');
        self::assertSelectorExists('nav.main-nav', 'La page (menu des catégories compris) est rendue malgré l\'EntityManager fermé.');
        self::assertEmailCount(0);

        $client->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('La session reste valide avec l\'ancien email.');
        self::assertSelectorTextContains('body', $email);
        self::assertSelectorTextNotContains('section.panel', $pris);
        self::assertNotNull($this->recharger($email));
    }

    // ------------------------------------------------------- CSRF et injection

    public function testUnJetonCsrfInvalideNeModifieRien(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));

        $this->soumettreProfil($client, ['firstName' => 'Pirate', '_token' => 'jeton-invalide']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Camille', $this->recharger($email)->getFirstName());
    }

    public function testLesChampsInjectesDansLePostSontIgnores(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $moi = $this->creerUtilisateur($email);
        $client->loginUser($moi);
        $autre = $this->creerUtilisateur();
        $hashAvant = $moi->getPassword();
        $idAvant = $moi->getId()->toRfc4122();

        $client->request('GET', '/fr/compte/profil');
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form();
        $valeurs = $formulaire->getPhpValues();
        $valeurs['profile_form']['firstName'] = 'Élodie';
        $valeurs['profile_form']['roles'] = ['ROLE_ADMIN'];
        $valeurs['profile_form']['id'] = $autre->getId()->toRfc4122();
        $valeurs['profile_form']['password'] = 'injecte';
        $valeurs['roles'] = ['ROLE_ADMIN'];
        $valeurs['id'] = $autre->getId()->toRfc4122();
        $client->request('POST', '/fr/compte/profil', $valeurs, [], $this->origine());

        self::assertResponseStatusCodeSame(422, 'Un champ supplémentaire dans le formulaire le rend invalide (« extra fields »), sans écriture.');
        $apres = $this->recharger($email);
        self::assertSame(['ROLE_USER'], $apres->getRoles());
        self::assertSame($hashAvant, $apres->getPassword());
        self::assertSame($idAvant, $apres->getId()->toRfc4122());
        self::assertSame('Camille', $apres->getFirstName());
        self::assertSame('Camille', $this->recharger($autre->getEmail())->getFirstName(), 'Un autre utilisateur n\'est jamais modifié.');
    }

    public function testSeulLUtilisateurConnecteEstModifieJamaisUnAutre(): void
    {
        $client = $this->creerClient();
        $moi = $this->creerUtilisateur();
        $autre = $this->creerUtilisateur();
        $client->loginUser($moi);

        $this->soumettreProfil($client, ['firstName' => 'Élodie']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame('Élodie', $this->recharger($moi->getEmail())->getFirstName());
        self::assertSame('Camille', $this->recharger($autre->getEmail())->getFirstName());
    }

    // --------------------------------------------------------- Accessibilité

    public function testAttributsDAccessibiliteDeLaPageProfil(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $client->request('GET', '/fr/compte/profil');

        self::assertSelectorExists('#profile_form_firstName[autocomplete="given-name"]');
        self::assertSelectorExists('#profile_form_lastName[autocomplete="family-name"]');
        self::assertSelectorExists('#profile_form_email[autocomplete="email"]');
        self::assertSelectorExists('#profile_form_currentPassword[autocomplete="current-password"]');
        self::assertSelectorNotExists('#profile_form_currentPassword[required]', 'Le mot de passe actuel est conditionnel : pas de required HTML.');
        self::assertSelectorExists('#profile_form_currentPassword[aria-describedby="profile_form_currentPassword_help"]');
        self::assertSelectorTextContains('#profile_form_currentPassword_help', 'Votre mot de passe actuel n\'est nécessaire que pour changer votre adresse email.');
        self::assertSelectorNotExists('[aria-invalid="true"]', 'Aucun champ en erreur au premier affichage.');
        self::assertSelectorExists('a[href="/fr/compte"]', 'Lien de retour vers le compte.');
        self::assertSelectorNotExists('section.auth-card script', 'Pas de JavaScript inline (CSP).');
    }

    public function testSeulsLesChampsEnErreurPortentAriaInvalid(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        $this->soumettreProfil($client, ['firstName' => str_repeat('a', 101)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#profile_form_firstName[aria-invalid="true"]');
        self::assertSelectorNotExists('#profile_form_lastName[aria-invalid="true"]');
        self::assertSelectorNotExists('#profile_form_email[aria-invalid="true"]');
    }
}
