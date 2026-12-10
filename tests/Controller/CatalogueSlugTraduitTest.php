<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Slugs de catégorie traduits : résolution, 301, repli, 404, sélecteur de langue (ADR 0006 § 6) ; nécessite le schéma des traductions. */
final class CatalogueSlugTraduitTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    /** Racine « Violon » traduite en en/es (pas en nl). */
    private function arbre(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $racine->addTranslation(new CategoryTranslation($racine, 'en', 'Violin', 'violins'));
        $racine->addTranslation(new CategoryTranslation($racine, 'es', 'Violín', 'violines'));
        $feuille = CategoryFactory::createOne(['name' => 'Archets', 'slug' => 'archets', 'parent' => $racine]);
        $produit = ProductFactory::createOne(['name' => 'Archet en fibre', 'category' => $feuille]);
        $produit->addTranslation(new ProductTranslation($produit, 'en', 'Carbon bow', 'English text'));
        $feuille->addTranslation(new CategoryTranslation($feuille, 'en', 'Bows', 'bows'));
        self::getContainer()->get('doctrine')->getManager()->flush();
    }

    public function testLeSlugTraduitEstCanoniqueDansSaLangue(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/en/catalogue/bows');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Bows');
        self::assertSelectorTextContains('body', 'Carbon bow');
    }

    public function testLeSlugFrancaisRedirigeEn301VersLeSlugTraduitEnConservantLaQuery(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/en/catalogue/violon?sort=price_asc&rare=1');

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/en/catalogue/violins?sort=price_asc&rare=1', 301);
    }

    public function testRepliSurLeSlugFrancaisSansTraductionDansLaLangue(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/nl/catalogus/violon');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Violon');
    }

    public function testLeSlugDUneAutreLangueEtrangereDonne404(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/en/catalogue/violines');

        self::assertResponseStatusCodeSame(404);
    }

    public function testLeSlugTraduitDonne404EnFrancais(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/fr/catalogue/violins');

        self::assertResponseStatusCodeSame(404);
    }

    public function testLeSelecteurDeLangueUtiliseLesSlugsTraduits(): void
    {
        $client = static::createClient();
        $this->arbre();

        $crawler = $client->request('GET', '/en/catalogue/violins');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[hreflang="es"][href="/es/catalogo/violines"]'));
        self::assertCount(1, $crawler->filter('a[hreflang="fr"][href="/fr/catalogue/violon"]'));
        // Pas de traduction néerlandaise : le slug français sert de repli.
        self::assertCount(1, $crawler->filter('a[hreflang="nl"][href="/nl/catalogus/violon"]'));
    }

    public function testLesProduitsSontAffichesDansLaLangueAvecRepli(): void
    {
        $client = static::createClient();
        $this->arbre();

        $client->request('GET', '/es/catalogo/archets');
        self::assertSelectorTextContains('body', 'Archet en fibre');

        $produit = self::getContainer()->get('doctrine')->getManager()->getRepository(Product::class)->findOneBy(['name' => 'Archet en fibre']);
        $client->request('GET', '/en/product/'.$produit->getId()->toRfc4122());
        self::assertSelectorTextContains('h1', 'Carbon bow');
        self::assertSelectorTextContains('.description', 'English text');
    }
}
