<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ProductTranslation;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\I18n\Locales;
use App\Tests\Support\ActionLiveTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Lot 7 de l'ADR 0006 : pages d'erreur, 429, composant Live sous /es, repli produit, parcours exhaustif des routes. */
final class PagesI18nTest extends WebTestCase
{
    use ActionLiveTrait;
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    /** @return iterable<string, array{string, string}> */
    public static function erreur404Provider(): iterable
    {
        yield 'fr' => ['fr', 'Page introuvable'];
        yield 'en' => ['en', 'Page not found'];
        yield 'es' => ['es', 'Página no encontrada'];
        yield 'nl' => ['nl', 'Pagina niet gevonden'];
    }

    #[DataProvider('erreur404Provider')]
    public function testLaPage404EstDansLaLangueDeLUrl(string $langue, string $titre): void
    {
        self::assertStringContainsString($titre, $this->rendreErreur('error404', $langue), 'La page 404 doit être dans la langue de la requête.');
    }

    /**
     * Non-régression (lot 7) : `src/Story/data/catalogue_translations.php` (simple tableau PHP) doit rester exclu de
     * `App\: resource: '../src/'` dans `config/services.yaml`, sinon le conteneur ne compile plus hors débogage
     * (`APP_DEBUG=0`), donc ni en production ni avec `cache:warmup --no-debug`.
     */
    public function testLeConteneurSeCompileSansDebug(): void
    {
        static::ensureKernelShutdown();
        $noyau = static::createKernel(['environment' => 'test', 'debug' => false]);
        $noyau->boot();

        // boot() lève une exception si le conteneur ne compile pas
        self::assertFalse($noyau->getContainer()->getParameter('kernel.debug'), 'Le conteneur doit se compiler avec APP_DEBUG=0.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function erreur403Provider(): iterable
    {
        yield 'fr' => ['fr', 'Accès refusé'];
        yield 'en' => ['en', 'Access denied'];
        yield 'es' => ['es', 'Acceso denegado'];
        yield 'nl' => ['nl', 'Toegang geweigerd'];
    }

    #[DataProvider('erreur403Provider')]
    public function testLaPage403EstDansLaLangueDeLUrl(string $langue, string $titre): void
    {
        self::assertStringContainsString($titre, $this->rendreErreur('error403', $langue), 'La page 403 doit être dans la langue de la requête.');
    }

    /**
     * Rend le gabarit d'erreur comme le fait TwigBundle (requête localisée en cours) : en test le mode débogage affiche la page
     * technique en anglais, et aucune route publique ne produit de 403.
     */
    private function rendreErreur(string $gabarit, string $langue): string
    {
        static::bootKernel();
        $requete = Request::create('/'.$langue.'/compte');
        $requete->attributes->set('_locale', $langue);
        $requete->setLocale($langue);
        $requete->setSession(new Session(new MockArraySessionStorage()));
        $conteneur = static::getContainer();
        $conteneur->get(RequestStack::class)->push($requete);
        $conteneur->get('translator')->setLocale($langue);

        return $conteneur->get('twig')->render('bundles/TwigBundle/Exception/'.$gabarit.'.html.twig', ['status_code' => 0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function inscription429Provider(): iterable
    {
        yield 'fr' => ['fr', 'inscription', 'Trop de tentatives'];
        yield 'en' => ['en', 'register', 'Too many attempts'];
        yield 'es' => ['es', 'registro', 'Demasiados intentos'];
        yield 'nl' => ['nl', 'registreren', 'Te veel pogingen'];
    }

    #[DataProvider('inscription429Provider')]
    public function testLaPage429DInscriptionEstDansLaLangueDeLUrl(string $langue, string $chemin, string $titre): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('POST', '/'.$langue.'/'.$chemin);
        }
        $page = $this->client->request('POST', '/'.$langue.'/'.$chemin);

        self::assertResponseStatusCodeSame(429);
        self::assertSame($langue, $page->filter('html')->attr('lang'));
        self::assertSelectorTextContains('h1', $titre);
    }

    /** @return iterable<string, array{string, string}> */
    public static function limitePaiementProvider(): iterable
    {
        yield 'en' => ['en', 'payment'];
        yield 'es' => ['es', 'pago'];
        yield 'nl' => ['nl', 'betaling'];
    }

    #[DataProvider('limitePaiementProvider')]
    public function testLaPage429DePaiementEstDansLaLangueDeLUrl(string $langue, string $chemin): void
    {
        $user = UserFactory::createOne();
        $order = \App\Factory\OrderFactory::createOne(['customer' => $user, 'lines' => [[ProductFactory::createOne(['stock' => 5, 'isPublished' => true]), 1]], 'locale' => $langue]);
        $this->client->loginUser($user);
        $id = $order->getId()->toRfc4122();

        for ($i = 0; $i < 11; ++$i) {
            $this->client->request('POST', sprintf('/%s/%s/%s/succes', $langue, $chemin, $id), ['_token' => 'invalide']);
        }

        self::assertResponseStatusCodeSame(429);
        self::assertSame($langue, $this->client->getCrawler()->filter('html')->attr('lang'));
        self::assertStringNotContainsString('Trop de', (string) $this->client->getResponse()->getContent(), 'Aucun texte français sous une URL non française.');
    }

    public function testLeComposantLiveDuPanierFonctionneSousEs(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Violon', 'priceInCents' => 1999, 'stock' => 5, 'isPublished' => true]);
        $id = $produit->getId()->toRfc4122();

        $this->actionLive('/es/producto/'.$id, 'AddToCartButtonComponent', 'add', updated: ['quantity' => 2]);
        self::assertResponseIsSuccessful();

        $this->actionLive('/es/carrito', 'CartLiveComponent', 'increment', ['id' => $id]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Votre panier', (string) $this->client->getResponse()->getContent());

        $page = $this->client->request('GET', '/es/carrito');
        self::assertSame('3', $page->filter('.cart-qty input')->first()->attr('value'));
        self::assertStringContainsString('59,97', (string) $this->client->getResponse()->getContent(), 'Total 3 x 19,99 en centimes entiers.');

        $this->actionLive('/es/carrito', 'CartLiveComponent', 'remove', ['id' => $id]);
        self::assertStringContainsString('Su carrito está vacío', (string) $this->client->getResponse()->getContent());
    }

    public function testUnProduitNonTraduitRetombeSurLeFrancaisSurLaPageProduit(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Archet français', 'description' => 'Description française', 'stock' => 5, 'isPublished' => true]);
        $id = $produit->getId()->toRfc4122();

        foreach (['nl' => '/nl/product/', 'es' => '/es/producto/'] as $chemin) {
            $this->client->request('GET', $chemin.$id);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Archet français');
            self::assertSelectorTextContains('.description', 'Description française');
        }
    }

    public function testUneTraductionPartielleNeCasseNiLeNomNiLaDescription(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Archet', 'description' => 'Description française', 'stock' => 5, 'isPublished' => true]);
        $produit->addTranslation(new ProductTranslation($produit, 'es', 'Arco', 'Descripción'));
        static::getContainer()->get('doctrine')->getManager()->flush();
        $id = $produit->getId()->toRfc4122();

        $this->client->request('GET', '/es/producto/'.$id);
        self::assertSelectorTextContains('h1', 'Arco');
        $this->client->request('GET', '/nl/product/'.$id);
        self::assertSelectorTextContains('h1', 'Archet');
    }

    /** Chaque route sans paramètre de chaque langue répond : succès (publique) ou redirection vers la connexion de la même langue. */
    public function testToutesLesRoutesSansParametreRepondentDansLesQuatreLangues(): void
    {
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();
        $testees = 0;
        foreach ($routes as $nom => $route) {
            $canonique = $route->getDefault('_canonical_route');
            if (!\is_string($canonique) || !str_starts_with($canonique, 'app_') || str_contains($route->getPath(), '{')
                || !\in_array('GET', $route->getMethods() ?: ['GET'], true) || str_contains($canonique, 'logout')) {
                continue;
            }
            $langue = (string) preg_replace('/^.*\./', '', $nom);
            self::assertContains($langue, Locales::SUPPORTED);

            $this->client->request('GET', $route->getPath());
            $code = $this->client->getResponse()->getStatusCode();
            self::assertContains($code, [200, 302], sprintf('%s (%s) ne doit pas répondre %d.', $nom, $route->getPath(), $code));
            if (302 === $code) {
                self::assertStringStartsWith('/'.$langue.'/', (string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_PATH), sprintf('%s doit rediriger dans la même langue.', $nom));
            }
            ++$testees;
        }

        self::assertGreaterThanOrEqual(4 * 6, $testees);
    }

    public function testChaqueCategorieEstAtteignableDansLesQuatreLangues(): void
    {
        CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);

        foreach (['fr' => 'catalogue', 'en' => 'catalogue', 'es' => 'catalogo', 'nl' => 'catalogus'] as $langue => $chemin) {
            $this->client->request('GET', sprintf('/%s/%s/violon', $langue, $chemin));
            self::assertResponseIsSuccessful(sprintf('Le slug français sert de repli en %s.', $langue));
        }
    }
}
