<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Routage localisé (ADR 0006, lot 1) : racine, chemins traduits, anciennes URL, sélecteur, accès protégé. */
final class LocalisationTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    /** @return iterable<string, array{string, string}> */
    public static function racineProvider(): iterable
    {
        yield 'sans en-tête' => ['', '/fr'];
        yield 'anglais' => ['en-GB,en;q=0.9', '/en'];
        yield 'espagnol' => ['es-ES,es;q=0.8,en;q=0.5', '/es'];
        yield 'néerlandais' => ['nl;q=0.9,fr;q=0.2', '/nl'];
        yield 'langue inconnue' => ['ja,zh;q=0.8', '/fr'];
    }

    #[DataProvider('racineProvider')]
    public function testRacineRedirigeSelonAcceptLanguage(string $enTete, string $cible): void
    {
        $client = static::createClient();
        $client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => $enTete]);

        self::assertResponseStatusCodeSame(302);
        self::assertResponseRedirects($cible);
        self::assertStringContainsString('Accept-Language', (string) $client->getResponse()->headers->get('Vary'));
    }

    /** @return iterable<string, array{string}> */
    public static function ancienneUrlProvider(): iterable
    {
        foreach (['/panier', '/catalogue', '/connexion', '/compte', '/produit/01a23b73-229c-7eb5-b75e-21e6e9d56ecc'] as $chemin) {
            yield $chemin => [$chemin];
        }
    }

    #[DataProvider('ancienneUrlProvider')]
    public function testAnciennesUrlSansPrefixeDonnent404(string $chemin): void
    {
        $client = static::createClient();
        $client->request('GET', $chemin);

        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function cheminsPubliesProvider(): iterable
    {
        foreach (['/fr/panier', '/en/cart', '/es/carrito', '/nl/winkelwagen', '/en/catalogue', '/es/catalogo', '/nl/catalogus', '/en/login', '/es/iniciar-sesion', '/nl/registreren', '/en', '/es', '/nl'] as $chemin) {
            yield $chemin => [$chemin];
        }
    }

    #[DataProvider('cheminsPubliesProvider')]
    public function testCheminsLocalisesRepondent(string $chemin): void
    {
        $client = static::createClient();
        $client->request('GET', $chemin);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('html[lang="%s"]', explode('/', ltrim($chemin, '/'))[0]));
    }

    public function testCheminDUneAutreLangueDonne404(): void
    {
        $client = static::createClient();
        // « /en/panier » : chemin français sous le préfixe anglais.
        $client->request('GET', '/en/panier');

        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function routesProtegeesProvider(): iterable
    {
        foreach (['/fr/compte', '/en/account', '/es/cuenta', '/nl/account', '/en/checkout', '/es/pedido', '/nl/bestellen'] as $chemin) {
            yield $chemin => [$chemin];
        }
    }

    #[DataProvider('routesProtegeesProvider')]
    public function testRoutesProtegeesRedirigentVersLaConnexionDansLaLangue(string $chemin): void
    {
        $client = static::createClient();
        $client->request('GET', $chemin);

        self::assertResponseRedirects();
        $langue = explode('/', ltrim($chemin, '/'))[0];
        $attendu = ['fr' => '/fr/connexion', 'en' => '/en/login', 'es' => '/es/iniciar-sesion', 'nl' => '/nl/inloggen'][$langue];
        self::assertStringEndsWith($attendu, (string) $client->getResponse()->headers->get('Location'));
    }

    public function testSelecteurDeLangueConserveLaPageEtLaRequete(): void
    {
        $client = static::createClient();
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);

        $page = $client->request('GET', '/fr/catalogue/violon?rare=1');
        self::assertResponseIsSuccessful();

        $liens = [];
        foreach ($page->filter('.lang-switcher a') as $a) {
            \assert($a instanceof \DOMElement);
            $liens[$a->getAttribute('lang')] = $a->getAttribute('href');
        }
        self::assertSame(['fr', 'en', 'es', 'nl'], array_keys($liens));
        self::assertSame('/es/catalogo/violon?rare=1', $liens['es']);
        self::assertSame('/nl/catalogus/violon?rare=1', $liens['nl']);
        self::assertSelectorExists('.lang-switcher a[lang="fr"][aria-current]');
        self::assertCount(5, $page->filter('link[rel="alternate"][hreflang]'));
        self::assertSelectorExists('link[rel="alternate"][hreflang="x-default"]');
        unset($racine);
    }

    public function testSelecteurDeLangueSurPageErreurRenvoieVersAccueil(): void
    {
        $client = static::createClient();
        $page = $client->request('GET', '/en/introuvable');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('en', $page->filter('html')->attr('lang'));
    }

    public function testLeLienDuProduitEtLeComposantLiveGardentLaLangue(): void
    {
        $client = static::createClient();
        $produit = ProductFactory::createOne();

        $page = $client->request('GET', '/es/producto/'.$produit->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $url = $page->filter('[data-live-name-value="AddToCartButtonComponent"]')->attr('data-live-url-value');
        self::assertStringContainsString('/es/_components/AddToCartButtonComponent', (string) $url);
    }

    public function testCompteConnecteAccedeALEspaceDansUneAutreLangue(): void
    {
        $client = static::createClient();
        $client->loginUser(UserFactory::createOne());

        $client->request('GET', '/nl/account');
        self::assertResponseIsSuccessful();
    }
}
