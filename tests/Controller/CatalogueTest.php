<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CatalogueTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    public function testAccueil(): void
    {
        $client = static::createClient();
        ProductFactory::createOne(['name' => 'Violon accueil']);

        $client->request('GET', '/fr');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Violon accueil');
    }

    public function testAccueilAfficheToutesLesCartesAttendues(): void
    {
        $client = static::createClient();
        ProductFactory::createMany(6, static fn (): array => ['translations' => [
            'en' => ['name' => 'Name', 'description' => 'Description'],
            'es' => ['name' => 'Nombre', 'description' => 'Descripción'],
        ]]);
        ProductFactory::new()->rare()->withImages(3)->many(5)->create();

        $crawler = $client->request('GET', '/fr');

        self::assertResponseIsSuccessful();
        // 4 pièces rares + 8 derniers produits (les rares y figurent aussi) : 12 cartes.
        self::assertCount(12, $crawler->filter('article.card'));
    }

    public function testCatalogueListeUniquementLesProduitsPublies(): void
    {
        $client = static::createClient();
        ProductFactory::createOne(['name' => 'Visible']);
        ProductFactory::createOne(['name' => 'Masqué', 'isPublished' => false]);

        $client->request('GET', '/fr/catalogue');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Visible');
        self::assertSelectorTextNotContains('body', 'Masqué');
    }

    public function testCategorieRacineAfficheLesProduitsDesSousCategories(): void
    {
        $client = static::createClient();
        $racine = CategoryFactory::createOne(['name' => 'Racine', 'slug' => 'racine']);
        $feuille = CategoryFactory::createOne(['name' => 'Feuille', 'slug' => 'feuille', 'parent' => $racine]);
        $autre = CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre', 'parent' => CategoryFactory::createOne()]);
        ProductFactory::createOne(['name' => 'Dans la feuille', 'category' => $feuille]);
        ProductFactory::createOne(['name' => 'Ailleurs', 'category' => $autre]);

        $client->request('GET', '/fr/catalogue/racine');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Dans la feuille');
        self::assertSelectorTextNotContains('body', 'Ailleurs');

        $client->request('GET', '/fr/catalogue/feuille');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Dans la feuille');
    }

    public function testCategorieInconnue404(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/catalogue/inexistante');

        self::assertResponseStatusCodeSame(404);
    }

    public function testFiltreRareEtTriParPrix(): void
    {
        $client = static::createClient();
        ProductFactory::createOne(['name' => 'Ordinaire', 'priceInCents' => 10_000]);
        ProductFactory::new(['name' => 'Joyau'])->rare()->create();

        $client->request('GET', '/fr/catalogue', ['rare' => '1', 'sort' => 'price_desc']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Joyau');
        self::assertSelectorTextNotContains('body', 'Ordinaire');
    }

    public function testTriParPrixCroissant(): void
    {
        $client = static::createClient();
        ProductFactory::createOne(['name' => 'Cher', 'priceInCents' => 90_000]);
        ProductFactory::createOne(['name' => 'Bon marché', 'priceInCents' => 10_000]);

        $crawler = $client->request('GET', '/fr/catalogue', ['sort' => 'price_asc']);

        self::assertResponseIsSuccessful();
        self::assertSame('Bon marché', trim($crawler->filter('.card h3')->first()->text()));
    }

    public function testTriInvalideRenvoie400(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/catalogue', ['sort' => 'n_importe_quoi']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testPageInvalideRenvoie400(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/catalogue', ['page' => '0']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testFichePubliee(): void
    {
        $client = static::createClient();
        $product = ProductFactory::new(['name' => 'Stradivari test'])->rare()->create();

        $client->request('GET', '/fr/produit/'.$product->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Stradivari test');
        self::assertSelectorTextContains('.price-large', '48'."\u{202F}".'500,00');
        self::assertSelectorTextContains('.specs', 'Giovanni Battista Ferrante');
    }

    public function testFicheNonPublieeRenvoie404(): void
    {
        $client = static::createClient();
        $product = ProductFactory::createOne(['isPublished' => false]);

        $client->request('GET', '/fr/produit/'.$product->getId());

        self::assertResponseStatusCodeSame(404);
    }

    public function testFicheUuidInconnuOuInvalideRenvoie404(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/produit/01a23b73-229c-7eb5-b75e-21e6e9d56ecc');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/fr/produit/pas-un-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testFicheSansImageAfficheLeVisuelDeRepli(): void
    {
        $client = static::createClient();
        $product = ProductFactory::createOne(['stock' => 0]);

        $client->request('GET', '/fr/produit/'.$product->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[src*="placeholder"]');
        self::assertSelectorTextContains('.stock', 'Épuisé');
    }
}
