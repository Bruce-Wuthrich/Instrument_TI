<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Parcours « mot de passe oublié » (ADR 0008) : demande, email, jeton, nouveau mot de passe, sessions, anti-énumération.
 * Les limiteurs sont dans `ResetPasswordLimitesTest`. Chaque test utilise une IP et des adresses aléatoires :
 * les limiteurs, persistés dans le cache, ne se partagent pas d'un test ou d'une exécution à l'autre.
 */
final class ResetPasswordTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    private const NOUVEAU_MOT_DE_PASSE = 'Nouveau-Mot-De-Passe-Solide-42!';

    /** Segment de chemin du jeton, par langue (le jeton est le dernier segment). */
    private const MOTIF_LIEN = '#href="(https?://[^"]*/(?:reinitialiser-mot-de-passe|reset-password|restablecer-contrasena|wachtwoord-herstellen)/([A-Za-z0-9]+))"#';

    /**
     * @return iterable<string, array{string}>
     */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr'];
        yield 'en' => ['en'];
        yield 'es' => ['es'];
        yield 'nl' => ['nl'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sujetsDesEmails(): iterable
    {
        yield 'fr' => ['fr', 'Réinitialisation de votre mot de passe', 'Votre mot de passe a été modifié'];
        yield 'en' => ['en', 'Reset your password', 'Your password has been changed'];
        yield 'es' => ['es', 'Restablecimiento de su contraseña', 'Su contraseña ha sido modificada'];
        yield 'nl' => ['nl', 'Uw wachtwoord herstellen', 'Uw wachtwoord is gewijzigd'];
    }

    // ---------------------------------------------------------------- Outils

    private function creerClient(): KernelBrowser
    {
        // Plusieurs clients par test (sessions distinctes) : l'ancien noyau est arrêté avant d'en démarrer un nouveau.
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));

        return $client;
    }

    private function courriel(): string
    {
        return 'reset-'.bin2hex(random_bytes(6)).'@test.fr';
    }

    /** @param array<string, mixed> $parametres */
    private function chemin(string $route, string $langue = 'fr', array $parametres = []): string
    {
        return self::getContainer()->get('router')->generate($route, ['_locale' => $langue] + $parametres);
    }

    private function demander(KernelBrowser $client, string $email, string $langue = 'fr', array $serveur = []): void
    {
        $crawler = $client->request('GET', $this->chemin('app_forgot_password_request', $langue));
        $formulaire = $crawler->filter('section.auth-card form')->form(['forgot_password_form[email]' => $email]);
        $client->submit($formulaire, [], $serveur);
    }

    /** Fait une demande pour `$user` et renvoie [email, jeton] de l'email envoyé. */
    private function demanderEtLireLEmail(KernelBrowser $client, User $user, string $langue = 'fr'): array
    {
        $this->demander($client, $user->getEmail(), $langue);
        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame(1, preg_match(self::MOTIF_LIEN, (string) $message->getHtmlBody(), $m), 'L\'email doit contenir le lien de réinitialisation.');

        return [$message, $m[2]];
    }

    /** Ouvre le lien (GET avec jeton, redirection, GET sans jeton) : la session du client porte alors le jeton. */
    private function ouvrirLeLien(KernelBrowser $client, string $jeton, string $langue = 'fr'): void
    {
        $client->request('GET', $this->chemin('app_reset_password', $langue, ['token' => $jeton]));
        self::assertResponseRedirects($this->chemin('app_reset_password', $langue));
        $client->followRedirect();
    }

    private function soumettre(KernelBrowser $client, string $premier, ?string $second = null, string $langue = 'fr', ?string $jetonCsrf = 'csrf-token', array $serveur = []): void
    {
        $champs = ['plainPassword' => ['first' => $premier, 'second' => $second ?? $premier]];
        if (null !== $jetonCsrf) {
            $champs['_token'] = $jetonCsrf;
        }
        $client->request('POST', $this->chemin('app_reset_password', $langue), ['reset_password_form' => $champs], [], $serveur);
    }

    private function hash(string $email): string
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email])->getPassword();
    }

    private function nombreDeDemandes(): int
    {
        return (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request');
    }

    private function motDePasseValide(string $email, string $motDePasse): bool
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return self::getContainer()->get(UserPasswordHasherInterface::class)
            ->isPasswordValid($em->getRepository(User::class)->findOneBy(['email' => $email]), $motDePasse);
    }

    private function seConnecter(KernelBrowser $client, string $email, string $motDePasse): void
    {
        $client->request('GET', '/fr/connexion');
        $client->submitForm('Se connecter', ['_username' => $email, '_password' => $motDePasse]);
    }

    // ------------------------------------------------------- Pages et accès

    #[DataProvider('langues')]
    public function testLesTroisPagesSontPubliquesEtRepondentDansChaqueLangue(string $langue): void
    {
        $client = $this->creerClient();

        $client->request('GET', $this->chemin('app_forgot_password_request', $langue));
        self::assertResponseIsSuccessful('La page de demande doit être accessible sans connexion.');
        self::assertSelectorExists('section.auth-card form input[type="email"]');
        self::assertSelectorExists('html[lang="'.$langue.'"]');

        $client->request('GET', $this->chemin('app_forgot_password_check_email', $langue));
        self::assertResponseIsSuccessful('La page « email envoyé » doit être accessible sans connexion.');
        self::assertSelectorExists('html[lang="'.$langue.'"]');

        // Sans jeton en session : redirection vers la demande (même langue) avec le message unique.
        $client->request('GET', $this->chemin('app_reset_password', $langue));
        self::assertResponseRedirects($this->chemin('app_forgot_password_request', $langue), null, 'La réinitialisation sans jeton doit renvoyer vers la demande.');
    }

    public function testLesCheminsLocalisesDesTroisRoutes(): void
    {
        $this->creerClient();

        self::assertSame('/fr/mot-de-passe-oublie', $this->chemin('app_forgot_password_request', 'fr'));
        self::assertSame('/en/forgot-password', $this->chemin('app_forgot_password_request', 'en'));
        self::assertSame('/es/contrasena-olvidada', $this->chemin('app_forgot_password_request', 'es'));
        self::assertSame('/nl/wachtwoord-vergeten', $this->chemin('app_forgot_password_request', 'nl'));
        self::assertSame('/fr/mot-de-passe-oublie/email-envoye', $this->chemin('app_forgot_password_check_email', 'fr'));
        self::assertSame('/en/reset-password', $this->chemin('app_reset_password', 'en'));
    }

    #[DataProvider('langues')]
    public function testLaPageDeConnexionProposeLeLienMotDePasseOublie(string $langue): void
    {
        $client = $this->creerClient();

        $client->request('GET', $this->chemin('app_login', $langue));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(
            sprintf('a[href="%s"]', $this->chemin('app_forgot_password_request', $langue)),
            'Le lien « mot de passe oublié » doit pointer vers la page de la même langue.',
        );
    }

    #[DataProvider('langues')]
    public function testLesTroisPagesSontEnNoStore(string $langue): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);

        $client->request('GET', $this->chemin('app_forgot_password_request', $langue));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'), 'Page de demande.');

        $client->request('GET', $this->chemin('app_forgot_password_check_email', $langue));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'), 'Page « email envoyé ».');

        [, $jeton] = $this->demanderEtLireLEmail($client, $user, $langue);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'), 'Réponse à la demande.');

        $client->request('GET', $this->chemin('app_reset_password', $langue, ['token' => $jeton]));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'), 'Redirection portant le jeton.');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'), 'Formulaire du nouveau mot de passe.');
        self::assertSelectorExists('html[lang="'.$langue.'"]');
    }

    public function testUtilisateurConnecteRedirigeVersLAccueilSurLesTroisRoutes(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne(['email' => $this->courriel()]));

        foreach (['app_forgot_password_request', 'app_forgot_password_check_email', 'app_reset_password'] as $route) {
            $client->request('GET', $this->chemin($route));
            self::assertResponseRedirects('/fr', null, $route.' doit renvoyer un utilisateur connecté vers l\'accueil.');
        }

        $client->request('POST', $this->chemin('app_forgot_password_request'), ['forgot_password_form' => ['email' => 'x@test.fr', '_token' => 'csrf-token']]);
        self::assertResponseRedirects('/fr');
        self::assertEmailCount(0);
    }

    // ------------------------------------------------------ Demande et email

    #[DataProvider('sujetsDesEmails')]
    public function testLEmailEstEnvoyeDansLaLangueDeLaDemandeAvecUnLienAbsoluLocalise(string $langue, string $sujet, string $sujetConfirmation): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel(), 'firstName' => 'Camille']);

        [$message, $jeton] = $this->demanderEtLireLEmail($client, $user, $langue);

        self::assertSame($sujet, $message->getSubject());
        self::assertSame($langue, $message->getLocale());
        $html = (string) $message->getHtmlBody();
        self::assertStringContainsString('<html lang="'.$langue.'">', $html);
        self::assertStringContainsString('Camille', $html);
        self::assertSame($user->getEmail(), $message->getTo()[0]->getAddress());
        self::assertStringStartsWith(
            'http://localhost:8000'.$this->chemin('app_reset_password', $langue).'/',
            $this->lien($html),
            'Le lien doit être absolu, fondé sur DEFAULT_URI et localisé.',
        );
        self::assertSame(40, strlen($jeton), 'Le jeton public du bundle fait 40 caractères.');
    }

    private function lien(string $html): string
    {
        preg_match(self::MOTIF_LIEN, $html, $m);

        return $m[1];
    }

    public function testLeLienNeDependPasDeLEnTeteHostDeLaRequete(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);

        $this->demander($client, $user->getEmail(), 'fr', ['HTTP_HOST' => 'pirate.example']);

        self::assertEmailCount(1);
        $envoye = self::getMailerMessage();
        \assert($envoye instanceof TemplatedEmail);
        $html = (string) $envoye->getHtmlBody();
        self::assertStringNotContainsString('pirate.example', $html, 'L\'en-tête Host ne doit jamais se retrouver dans le lien.');
        self::assertStringContainsString('http://localhost:8000/fr/reinitialiser-mot-de-passe/', $html);
    }

    public function testLaReponseEstIdentiquePourUnEmailConnuEtInconnu(): void
    {
        $connu = UserFactory::createOne(['email' => $this->courriel()]);
        $reponses = [];

        foreach ([$connu->getEmail(), $this->courriel()] as $i => $email) {
            $client = $this->creerClient();
            $this->demander($client, $email);
            $statut = $client->getResponse()->getStatusCode();
            $cible = $client->getResponse()->headers->get('Location');
            $emails = count(self::getMailerMessages());
            $client->followRedirect();
            $reponses[$i] = [$statut, $cible, $client->getResponse()->getStatusCode(), $client->getResponse()->getContent(), $emails];
        }

        self::assertSame(302, $reponses[0][0]);
        self::assertSame('/fr/mot-de-passe-oublie/email-envoye', $reponses[0][1]);
        self::assertSame($reponses[0][0], $reponses[1][0], 'Même statut.');
        self::assertSame($reponses[0][1], $reponses[1][1], 'Même cible de redirection.');
        self::assertSame($reponses[0][2], $reponses[1][2], 'Même statut de la page suivante.');
        self::assertSame($reponses[0][3], $reponses[1][3], 'Même contenu de la page suivante.');
        self::assertSame(1, $reponses[0][4], 'Email envoyé pour le compte connu.');
        self::assertSame(0, $reponses[1][4], 'Aucun email pour l\'adresse inconnue.');
    }

    public function testLaCasseEtLesEspacesDeLAdresseSontNormalises(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        UserFactory::createOne(['email' => $email]);

        $this->demander($client, '  '.mb_strtoupper($email).' ');

        self::assertEmailCount(1, message: 'L\'adresse doit être normalisée (minuscules, sans espaces).');
    }

    public function testUneAdresseInvalideRenvoie422SansEmail(): void
    {
        $client = $this->creerClient();

        $this->demander($client, 'pas-un-email');

        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
    }

    public function testDemandeRepeteeDansLesQuinzeMinutesNEnvoiePasDeSecondEmail(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);

        $this->demanderEtLireLEmail($client, $user);
        $premiereCible = $client->getResponse()->headers->get('Location');

        self::mockTime(new \DateTimeImmutable('2026-12-13 10:10:00'));
        $this->demander($client, $user->getEmail());

        self::assertResponseStatusCodeSame(302);
        self::assertSame($premiereCible, $client->getResponse()->headers->get('Location'), 'Même réponse que la première demande.');
        self::assertEmailCount(0, message: 'Aucun second email dans les 15 minutes.');
        self::assertSame(1, $this->nombreDeDemandes(), 'Une seule demande en base.');
    }

    public function testDemandeApresQuinzeMinutesEnvoieUnNouvelEmail(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        $this->demanderEtLireLEmail($client, $user);

        self::mockTime(new \DateTimeImmutable('2026-12-13 10:16:00'));
        $this->demander($client, $user->getEmail());

        self::assertResponseRedirects();
        self::assertEmailCount(1, message: 'Après 15 minutes, un nouvel email doit partir.');
    }

    // ------------------------------------------------------ Parcours complet

    public function testParcoursCompletDeReinitialisation(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email, 'firstName' => 'Louise']);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $ancienHash = $this->hash($email);

        // GET avec jeton : redirection vers l'URL sans jeton.
        $client->request('GET', '/fr/reinitialiser-mot-de-passe/'.$jeton);
        self::assertResponseRedirects('/fr/reinitialiser-mot-de-passe');
        self::assertStringNotContainsString($jeton, (string) $client->getResponse()->headers->get('Location'));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($jeton, $client->getRequest()->getUri(), 'Le jeton ne doit plus figurer dans l\'URL finale.');
        self::assertStringNotContainsString($jeton, (string) $client->getResponse()->getContent(), 'Le jeton ne doit pas être réaffiché dans la page.');

        // POST du nouveau mot de passe.
        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);
        self::assertResponseRedirects('/fr/connexion');
        self::assertEmailCount(1, message: 'Un email « mot de passe modifié » doit partir.');
        $changement = self::getMailerMessage();
        \assert($changement instanceof TemplatedEmail);
        self::assertSame('Votre mot de passe a été modifié', $changement->getSubject());
        self::assertSame($email, $changement->getTo()[0]->getAddress());
        self::assertStringContainsString('Louise', (string) $changement->getHtmlBody());

        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Votre mot de passe a été modifié');

        // Effets en base.
        self::assertNotSame($ancienHash, $this->hash($email));
        self::assertSame(0, $this->nombreDeDemandes(), 'Les demandes du compte doivent être supprimées.');
        self::assertTrue($this->motDePasseValide($email, self::NOUVEAU_MOT_DE_PASSE));
        self::assertFalse($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD));

        // Connexion : OK avec le nouveau, KO avec l'ancien.
        $this->seConnecter($client, $email, UserFactory::DEMO_PASSWORD);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Identifiants incorrects.');
        $this->seConnecter($client, $email, self::NOUVEAU_MOT_DE_PASSE);
        self::assertResponseRedirects('/fr');
    }

    #[DataProvider('sujetsDesEmails')]
    public function testLEmailDeConfirmationEstDansLaLangueDeLaReinitialisation(string $langue, string $sujetDemande, string $sujetConfirmation): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user, $langue);
        $this->ouvrirLeLien($client, $jeton, $langue);

        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE, null, $langue);

        self::assertResponseRedirects($this->chemin('app_login', $langue));
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        \assert($message instanceof TemplatedEmail);
        self::assertSame($sujetConfirmation, $message->getSubject());
        self::assertSame($langue, $message->getLocale());
        self::assertStringContainsString('<html lang="'.$langue.'">', (string) $message->getHtmlBody());
        self::assertStringContainsString(
            'http://localhost:8000'.$this->chemin('app_forgot_password_request', $langue),
            (string) $message->getHtmlBody(),
            'Le lien « ce n\'est pas moi » doit mener à la demande, dans la langue.',
        );
    }

    public function testUnAdministrateurPeutReinitialiserSonMotDePasse(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $admin = UserFactory::new()->admin()->create(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $admin);
        $this->ouvrirLeLien($client, $jeton);

        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);

        self::assertResponseRedirects('/fr/connexion');
        self::assertTrue($this->motDePasseValide($email, self::NOUVEAU_MOT_DE_PASSE));
    }

    public function testLesAutresSessionsDuCompteSontDeconnecteesApresLaReinitialisation(): void
    {
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);

        // Session ouverte par le formulaire de connexion (hash du mot de passe actuel dans le jeton de session).
        $ancienneSession = $this->creerClient();
        $this->seConnecter($ancienneSession, $email, UserFactory::DEMO_PASSWORD);
        self::assertResponseRedirects('/fr');
        $ancienneSession->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('La session doit être valide avant la réinitialisation.');

        $client = $this->creerClient();
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);
        self::assertResponseRedirects('/fr/connexion');

        self::getClient($ancienneSession);
        $ancienneSession->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion', null, 'L\'ancienne session doit être déconnectée.');
    }

    // --------------------------------------------------------- Jetons refusés

    private function assertLienInvalide(KernelBrowser $client): void
    {
        self::assertResponseRedirects('/fr/mot-de-passe-oublie');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-error', 'Ce lien de réinitialisation est invalide ou a expiré.');
    }

    public function testJetonAbsentAfficheLeMessageUnique(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/reinitialiser-mot-de-passe');

        $this->assertLienInvalide($client);
    }

    public function testJetonReutiliseAfficheLeMessageUnique(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);
        self::assertResponseRedirects('/fr/connexion');

        $autre = $this->creerClient();
        $autre->request('GET', '/fr/reinitialiser-mot-de-passe/'.$jeton);
        $autre->followRedirect();

        $this->assertLienInvalide($autre);
    }

    public function testJetonModifieAfficheLeMessageUnique(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $modifie = substr($jeton, 0, -1).('a' === substr($jeton, -1) ? 'b' : 'a');

        $client->request('GET', '/fr/reinitialiser-mot-de-passe/'.$modifie);
        $client->followRedirect();

        $this->assertLienInvalide($client);
    }

    public function testJetonTropLongEstRefuseSansEtreStocke(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/reinitialiser-mot-de-passe/'.str_repeat('a', 200));
        self::assertResponseRedirects('/fr/reinitialiser-mot-de-passe');
        $client->followRedirect();

        $this->assertLienInvalide($client);
    }

    /**
     * La redirection qui retire le jeton de l'URL interdit tout Referer (jeton valide, inconnu ou trop long) ;
     * la page du formulaire, sans jeton dans l'URL, ne pose pas cet en-tête (politique globale de nginx).
     */
    #[DataProvider('langues')]
    public function testLaRedirectionQuiRetireLeJetonEstEnNoReferrer(string $langue): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user, $langue);

        foreach ([$jeton, str_repeat('b', 40), str_repeat('a', 200)] as $valeur) {
            $client->request('GET', $this->chemin('app_reset_password', $langue, ['token' => $valeur]));
            self::assertResponseRedirects($this->chemin('app_reset_password', $langue));
            self::assertSame(['no-referrer'], $client->getResponse()->headers->all('referrer-policy'), 'Un seul en-tête, no-referrer.');
        }

        $this->ouvrirLeLien($client, $jeton, $langue);
        self::assertResponseIsSuccessful();
        self::assertFalse($client->getResponse()->headers->has('Referrer-Policy'));
    }

    public function testJetonExpireApresUneHeureHorlogeSimulee(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);

        // Encore valable à 59 minutes.
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:59:00'));
        $this->ouvrirLeLien($client, $jeton);
        self::assertResponseIsSuccessful();

        self::mockTime(new \DateTimeImmutable('2026-12-13 11:00:01'));
        $client->request('GET', '/fr/reinitialiser-mot-de-passe');

        $this->assertLienInvalide($client);
    }

    public function testJetonExpireParExpiresAtVieilliEnBase(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        self::getContainer()->get('doctrine')->getConnection()
            ->executeStatement('UPDATE reset_password_request SET expires_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE)');

        $client->request('GET', '/fr/reinitialiser-mot-de-passe/'.$jeton);
        $client->followRedirect();

        $this->assertLienInvalide($client);
    }

    public function testJetonExpirePendantLaSaisieRefuseLeFormulaire(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $ancienHash = $this->hash($email);

        self::mockTime(new \DateTimeImmutable('2026-12-13 12:00:00'));
        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);

        $this->assertLienInvalide($client);
        self::assertSame($ancienHash, $this->hash($email), 'Le mot de passe ne doit pas changer avec un jeton expiré.');
        self::assertEmailCount(0);
    }

    // ------------------------------------------ Mot de passe et CSRF refusés

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function motsDePasseRefuses(): iterable
    {
        yield 'trop court' => ['Ab1!x', null];
        yield 'faible' => ['1234567890', null];
        yield 'confirmation différente' => [self::NOUVEAU_MOT_DE_PASSE, 'Autre-Mot-De-Passe-Solide-99!'];
    }

    #[DataProvider('motsDePasseRefuses')]
    public function testMotDePasseRefuseRenvoie422EtLeMotDePasseResteInchange(string $premier, ?string $second): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $ancienHash = $this->hash($email);

        $this->soumettre($client, $premier, $second);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($ancienHash, $this->hash($email), 'Le mot de passe ne doit pas changer.');
        self::assertSame(1, $this->nombreDeDemandes(), 'La demande doit rester utilisable.');
        self::assertEmailCount(0);
    }

    /** Bug de production (rapporté) : un champ vide donne `null` à une propriété `string` du DTO, d'où une erreur 500 au lieu d'un 422. */
    public function testMotDePasseVideRenvoie422EtNonUneErreur500(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $ancienHash = $this->hash($email);

        $this->soumettre($client, '', '');

        self::assertResponseStatusCodeSame(422);
        self::assertSame($ancienHash, $this->hash($email));
    }

    public function testApresUneErreurLeMemeLienResteUtilisable(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);

        $this->soumettre($client, '1234567890');
        self::assertResponseStatusCodeSame(422);
        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE);

        self::assertResponseRedirects('/fr/connexion');
        self::assertTrue($this->motDePasseValide($email, self::NOUVEAU_MOT_DE_PASSE));
    }

    /**
     * @return iterable<string, array{?string, array<string, string>}>
     */
    public static function csrfRefuses(): iterable
    {
        yield 'jeton absent' => [null, []];
        yield 'jeton invalide' => ['invalide', []];
        yield 'origine étrangère' => ['csrf-token', ['HTTP_ORIGIN' => 'https://site-malveillant.example', 'HTTP_REFERER' => 'https://site-malveillant.example/', 'HTTP_SEC_FETCH_SITE' => 'cross-site']];
    }

    /**
     * @param array<string, string> $serveur
     */
    #[DataProvider('csrfRefuses')]
    public function testCsrfRefuseLaReinitialisationEtLeMotDePasseResteInchange(?string $jetonCsrf, array $serveur): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $user = UserFactory::createOne(['email' => $email]);
        [, $jeton] = $this->demanderEtLireLEmail($client, $user);
        $this->ouvrirLeLien($client, $jeton);
        $ancienHash = $this->hash($email);

        $this->soumettre($client, self::NOUVEAU_MOT_DE_PASSE, null, 'fr', $jetonCsrf, $serveur);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($ancienHash, $this->hash($email), 'Le mot de passe ne doit pas changer sans CSRF valide.');
        self::assertSame(1, $this->nombreDeDemandes());
        self::assertEmailCount(0);
    }

    /**
     * @param array<string, string> $serveur
     */
    #[DataProvider('csrfRefuses')]
    public function testCsrfRefuseLaDemandeSansEmail(?string $jetonCsrf, array $serveur): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['email' => $this->courriel()]);
        $champs = ['email' => $user->getEmail()];
        // Premier appel : le navigateur de test enverra ensuite un Referer (CSRF sans état).
        $client->request('GET', '/fr/mot-de-passe-oublie');
        if (null !== $jetonCsrf) {
            $champs['_token'] = $jetonCsrf;
        }

        $client->request('POST', '/fr/mot-de-passe-oublie', ['forgot_password_form' => $champs], [], $serveur);

        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
        self::assertSame(0, $this->nombreDeDemandes());
    }
}
