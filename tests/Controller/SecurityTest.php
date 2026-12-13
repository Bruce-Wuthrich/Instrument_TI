<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Yaml\Yaml;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class SecurityTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private const STRONG_PASSWORD = 'Violoncelle-Stradivari-1707!';

    public function testPageDeConnexion(): void
    {
        $client = $this->creerClient();
        $client->request('GET', '/fr/connexion');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testConnexionReussie(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        $this->seConnecter($client, 'client@test.fr', UserFactory::DEMO_PASSWORD);

        self::assertResponseRedirects('/fr');
        $client->followRedirect();
        self::assertSelectorTextContains('.slot-account', 'Mon compte');
    }

    public function testConnexionEchoueeMessageGenerique(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        // Email existant avec mauvais mot de passe, puis email inconnu : même message.
        $this->seConnecter($client, 'client@test.fr', 'mauvais');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Identifiants incorrects.');
        $messageExistant = $client->getCrawler()->filter('.flash-error')->text();

        $this->seConnecter($client, 'inconnu@test.fr', 'mauvais');
        $client->followRedirect();
        self::assertSame($messageExistant, $client->getCrawler()->filter('.flash-error')->text());
    }

    public function testJetonCsrfInvalideRefuse(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        $client->request('GET', '/fr/connexion');
        $client->submitForm('Se connecter', ['_username' => 'client@test.fr', '_password' => UserFactory::DEMO_PASSWORD, '_csrf_token' => 'invalide']);

        self::assertResponseRedirects('/fr/connexion');
        $client->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testInscriptionValide(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/inscription');
        self::assertResponseIsSuccessful();
        $client->submitForm('Créer mon compte', $this->donneesInscription());

        self::assertResponseRedirects('/fr/compte');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bienvenue, Camille');

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'camille@test.fr']);
        self::assertInstanceOf(User::class, $user);
        self::assertNotSame(self::STRONG_PASSWORD, $user->getPassword());
        self::assertStringStartsNotWith(self::STRONG_PASSWORD, $user->getPassword());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testInscriptionEmailDejaPris(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'camille@test.fr']);

        $client->request('GET', '/fr/inscription');
        $client->submitForm('Créer mon compte', $this->donneesInscription());

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Un compte existe déjà avec cet email.');
    }

    public function testInscriptionMotsDePasseDifferents(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/inscription');
        $donnees = $this->donneesInscription();
        $donnees['registration_form[plainPassword][second]'] = 'Autre-Mot-De-Passe-99!';
        $client->submitForm('Créer mon compte', $donnees);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Les deux mots de passe ne sont pas identiques.');
        self::assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'camille@test.fr']));
    }

    public function testInscriptionMotDePasseFaibleRefuse(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/inscription');
        $donnees = $this->donneesInscription();
        $donnees['registration_form[plainPassword][first]'] = $donnees['registration_form[plainPassword][second]'] = '1234567890';
        $client->submitForm('Créer mon compte', $donnees);

        self::assertResponseStatusCodeSame(422);
    }

    /** Audit P3 : deux mots de passe vides donnent un 422, jamais une erreur 500 (`null` dans le DTO). */
    public function testInscriptionMotsDePasseVidesRenvoie422(): void
    {
        $client = $this->creerClient();

        $client->request('GET', '/fr/inscription');
        $donnees = $this->donneesInscription();
        $donnees['registration_form[plainPassword][first]'] = $donnees['registration_form[plainPassword][second]'] = '';
        $client->submitForm('Créer mon compte', $donnees);

        self::assertResponseStatusCodeSame(422);
        self::assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'camille@test.fr']));
    }

    public function testCompteAnonymeRedirigeVersConnexion(): void
    {
        $client = $this->creerClient();
        $client->request('GET', '/fr/compte');

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testCompteConnecte(): void
    {
        $client = $this->creerClient();
        $user = UserFactory::createOne(['firstName' => 'Louise', 'lastName' => 'Martin', 'email' => 'louise@test.fr']);

        $client->loginUser($user);
        $client->request('GET', '/fr/compte');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Louise Martin');
        self::assertSelectorTextContains('body', 'louise@test.fr');
        self::assertSelectorTextContains('body', 'Mes commandes');
    }

    public function testUtilisateurConnecteRedirigeDepuisConnexionEtInscription(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('GET', '/fr/connexion');
        self::assertResponseRedirects('/fr');
        $client->request('GET', '/fr/inscription');
        self::assertResponseRedirects('/fr');
    }

    public function testDeconnexion(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('GET', '/fr');
        $client->submitForm('Déconnexion');
        self::assertResponseRedirects('/fr');

        $client->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testDeconnexionRefuseeSansJetonCsrf(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('POST', '/fr/deconnexion', ['_csrf_token' => 'invalide']);
        $client->followRedirects();
        $client->request('GET', '/fr/compte');

        self::assertResponseIsSuccessful();
    }

    public function testControleAccesAdminReserveAuRoleAdmin(): void
    {
        static::bootKernel();
        $decision = static::getContainer()->get(AccessDecisionManagerInterface::class);
        $user = UserFactory::createOne();
        $admin = UserFactory::new()->admin()->create();

        $jetonUser = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $jetonAdmin = new UsernamePasswordToken($admin, 'main', $admin->getRoles());

        self::assertFalse($decision->decide($jetonUser, ['ROLE_ADMIN']));
        self::assertTrue($decision->decide($jetonAdmin, ['ROLE_ADMIN']));
        // role_hierarchy : ROLE_ADMIN hérite de ROLE_USER.
        self::assertTrue($decision->decide($jetonAdmin, ['ROLE_USER']));
    }

    public function testAccessControlDeclareDansLaConfiguration(): void
    {
        // Aucune route /admin n'existe encore (le routeur répondrait 404 avant le pare-feu) :
        // on vérifie donc directement les règles déclarées.
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/security.yaml');
        $reglesChemin = array_column($config['security']['access_control'], 'roles', 'path');
        $reglesRoute = array_column($config['security']['access_control'], 'roles', 'route');

        self::assertSame('ROLE_ADMIN', $reglesChemin['^/admin']);
        // Chemins traduits (ADR 0006) : règle par nom de route canonique.
        self::assertSame('ROLE_USER', $reglesRoute['^app_(account|checkout|order_|fake_payment)']);
        self::assertSame('ROLE_USER', $config['security']['role_hierarchy']['ROLE_ADMIN']);
    }

    public function testLimiteurInscription429(): void
    {
        $client = $this->creerClient();

        for ($i = 0; $i < 5; ++$i) {
            $client->request('POST', '/fr/inscription');
            self::assertResponseIsSuccessful();
        }
        $client->request('POST', '/fr/inscription');

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('body', 'Trop de tentatives');
    }

    public function testInscriptionRefuseeAvecOrigineEtrangere(): void
    {
        $client = $this->creerClient();
        $crawler = $client->request('GET', '/fr/inscription');
        $valeurs = $crawler->selectButton('Créer mon compte')->form($this->donneesInscription())->getPhpValues();

        $client->request('POST', '/fr/inscription', $valeurs, [], ['HTTP_ORIGIN' => 'https://site-malveillant.example', 'HTTP_REFERER' => 'https://site-malveillant.example/', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(422);
        self::assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'camille@test.fr']));
    }

    public function testInjectionDeRolesRefusee(): void
    {
        $client = $this->creerClient();
        $crawler = $client->request('GET', '/fr/inscription');
        $valeurs = $crawler->selectButton('Créer mon compte')->form($this->donneesInscription())->getPhpValues();
        $valeurs['registration_form']['roles'] = ['ROLE_ADMIN'];

        $client->request('POST', '/fr/inscription', $valeurs);

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'camille@test.fr']);
        self::assertTrue(null === $user || !in_array('ROLE_ADMIN', $user->getRoles(), true));
        self::assertResponseStatusCodeSame(422);
    }

    public function testTargetPathExterneIgnore(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        $crawler = $client->request('GET', '/fr/connexion');
        $valeurs = $crawler->selectButton('Se connecter')->form(['_username' => 'client@test.fr', '_password' => UserFactory::DEMO_PASSWORD])->getPhpValues();
        $valeurs['_target_path'] = 'https://site-malveillant.example/';
        $client->request('POST', '/fr/connexion', $valeurs);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('malveillant', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testIdentifiantDeSessionChangeApresConnexion(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        $client->request('GET', '/fr/connexion');
        $avant = $client->getCookieJar()->get('MOCKSESSID')?->getValue();
        $client->submitForm('Se connecter', ['_username' => 'client@test.fr', '_password' => UserFactory::DEMO_PASSWORD]);
        $apres = $client->getCookieJar()->get('MOCKSESSID')?->getValue();

        self::assertNotSame('', (string) $apres);
        self::assertNotSame($avant, $apres);
    }

    public function testThrottlingConnexionALaSixiemeTentative(): void
    {
        $client = $this->creerClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        for ($i = 0; $i < 5; ++$i) {
            $this->seConnecter($client, 'client@test.fr', 'mauvais');
        }
        // 6e tentative, même avec le bon mot de passe : bloquée.
        $this->seConnecter($client, 'client@test.fr', UserFactory::DEMO_PASSWORD);
        $client->followRedirect();

        self::assertSelectorTextContains('.flash-error', 'Trop de tentatives');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cheminsDeDeconnexion(): iterable
    {
        yield 'fr' => ['/fr/deconnexion'];
        yield 'en' => ['/en/logout'];
        yield 'es' => ['/es/cerrar-sesion'];
        yield 'nl' => ['/nl/uitloggen'];
    }

    #[DataProvider('cheminsDeDeconnexion')]
    public function testDeconnexionEnGetRefusee405EtResteConnecte(string $chemin): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('GET', $chemin);
        self::assertResponseStatusCodeSame(405);

        $client->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('cheminsDeDeconnexion')]
    public function testDeconnexionEnPostSansJetonResteConnecte(string $chemin): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('POST', $chemin);
        self::assertResponseRedirects();

        $client->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
    }

    public function testDeconnexionEnAnglaisAvecJetonValide(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('GET', '/en');
        $client->submitForm('Log out');
        self::assertResponseRedirects('/en');

        $client->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testDeconnexionRefuseeRedirigeAvecMessage(): void
    {
        $client = $this->creerClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('POST', '/fr/deconnexion', ['_csrf_token' => 'invalide']);

        self::assertResponseRedirects('/fr');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'déconnexion a été refusée');
    }

    /**
     * Client avec une IP aléatoire : les limiteurs (connexion, inscription), persistés dans le cache,
     * ne se partagent ainsi pas d'un test ou d'une exécution à l'autre.
     */
    private function creerClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));

        return $client;
    }

    private function seConnecter(KernelBrowser $client, string $email, string $motDePasse): void
    {
        $client->request('GET', '/fr/connexion');
        $client->submitForm('Se connecter', ['_username' => $email, '_password' => $motDePasse]);
    }

    /**
     * @return array<string, string>
     */
    private function donneesInscription(): array
    {
        return [
            'registration_form[firstName]' => 'Camille',
            'registration_form[lastName]' => 'Dupont',
            'registration_form[email]' => 'camille@test.fr',
            'registration_form[plainPassword][first]' => self::STRONG_PASSWORD,
            'registration_form[plainPassword][second]' => self::STRONG_PASSWORD,
        ];
    }
}
