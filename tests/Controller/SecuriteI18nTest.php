<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CategoryTranslation;
use App\Factory\CategoryFactory;
use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Durcissement de l'audit du lot 8 : requête recopiée (M1, B3), `access_control` (B1), redirection après connexion (I5). */
final class SecuriteI18nTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    /** Routes `app_*` volontairement publiques : toute autre route applicative exige une connexion. */
    private const ROUTES_PUBLIQUES = [
        'app_root', 'app_home', 'app_catalogue', 'app_catalogue_category', 'app_product_show',
        'app_cart', 'app_login', 'app_logout', 'app_register', 'app_forgot_password_request', 'app_forgot_password_check_email', 'app_reset_password',
    ];

    private function arbre(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $racine->addTranslation(new CategoryTranslation($racine, 'en', 'Violin', 'violins'));
        self::getContainer()->get('doctrine')->getManager()->flush();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requetesParasites(): iterable
    {
        yield '_locale inconnue' => ['?_locale=xx'];
        yield '_locale tableau' => ['?_locale[]=a'];
        yield '_locale valide' => ['?_locale=nl'];
        yield '_fragment' => ['?_fragment=x'];
        yield 'paramètre inconnu' => ['?foo=bar'];
    }

    #[DataProvider('requetesParasites')]
    public function testLaRedirectionDuSlugFrancaisIgnoreLesParametresParasites(string $query): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/en/catalogue/violon'.$query);

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/en/catalogue/violins', 301);
    }

    public function testLaRedirectionDuSlugFrancaisConserveLesFiltresLegitimes(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/en/catalogue/violon?sort=price_asc&rare=1&page=2&_locale=nl&_fragment=x');

        self::assertResponseRedirects('/en/catalogue/violins?sort=price_asc&rare=1&page=2', 301);
    }

    public function testLeSelecteurDeLangueEtHreflangIgnorentLesParametresParasites(): void
    {
        $client = static::createClient();
        $this->arbre();

        $crawler = $client->request('GET', '/en/catalogue/violins?sort=price_asc&_locale[]=a&_fragment=x&foo=bar&rare=1');

        self::assertResponseIsSuccessful();
        // Sélecteur : filtres légitimes conservés, rien d'autre.
        self::assertCount(1, $crawler->filter('a[hreflang="fr"][href="/fr/catalogue/violon?sort=price_asc&rare=1"]'));
        // Alternates SEO : aucune chaîne de requête.
        $liens = $crawler->filter('link[rel="alternate"][hreflang]');
        self::assertGreaterThan(0, $liens->count());
        foreach ($liens->each(static fn ($lien): ?string => $lien->attr('href')) as $href) {
            self::assertStringNotContainsString('?', (string) $href);
        }
    }

    public function testToutesLesRoutesApplicativesNonPubliquesExigentUneConnexion(): void
    {
        $client = static::createClient();
        /** @var RouterInterface $router */
        $router = self::getContainer()->get('router');

        $verifiees = 0;
        foreach ($router->getRouteCollection() as $name => $route) {
            if (!str_ends_with($name, '.fr') || !str_starts_with($name, 'app_')) {
                continue;
            }
            $canonique = substr($name, 0, -3);
            if (str_starts_with($canonique, 'app_admin_') || \in_array($canonique, self::ROUTES_PUBLIQUES, true)) {
                continue;
            }
            $path = preg_replace_callback('/\{([^}]+)\}/', static function (array $m) use ($route): string {
                $exigence = (string) $route->getRequirement($m[1]);

                // Valeur énumérée (`a|b|c`) : la première ; sinon un UUID valide.
                return str_contains($exigence, '|') ? explode('|', $exigence)[0] : '0190b5a0-0000-7000-8000-000000000000';
            }, $route->getPath());
            $client->request($route->getMethods()[0] ?? 'GET', $path);

            self::assertResponseRedirects('/fr/connexion', 302, sprintf('La route « %s » devrait exiger une connexion.', $canonique));
            ++$verifiees;
        }

        self::assertGreaterThanOrEqual(5, $verifiees, 'Le parcours du routeur ne trouve plus les routes protégées.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cibleExternes(): iterable
    {
        yield 'https' => ['https://evil.example'];
        yield 'protocole relatif' => ['//evil.example'];
        yield 'antislash' => ['\\\\evil.example'];
        yield 'slash antislash' => ['/\\evil.example'];
    }

    #[DataProvider('cibleExternes')]
    public function testLaRedirectionApresConnexionResteSurLeSite(string $cible): void
    {
        $client = static::createClient();
        UserFactory::createOne(['email' => 'client@test.fr']);

        $crawler = $client->request('GET', '/fr/connexion?_target_path='.rawurlencode($cible));
        $valeurs = $crawler->selectButton('Se connecter')->form(['_username' => 'client@test.fr', '_password' => UserFactory::DEMO_PASSWORD])->getPhpValues();
        $client->request('POST', '/fr/connexion', $valeurs);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        // Symfony rend l'URL absolue sur l'hôte du site : « //evil.example » devient un simple chemin de localhost.
        self::assertSame('localhost', parse_url($location, \PHP_URL_HOST), $location);
    }
}
