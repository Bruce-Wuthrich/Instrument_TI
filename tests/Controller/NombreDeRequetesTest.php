<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CategoryTranslation;
use App\Entity\ProductTranslation;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Garde-fou contre le retour d'un N+1 (ADR 0006, lot 7) : le nombre de requêtes SQL ne doit pas croître avec le nombre
 * de produits ou de catégories traduits. On compare 3 puis 12 produits : l'écart doit rester nul (ou quasi nul).
 */
final class NombreDeRequetesTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private function creerProduits(int $nombre): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon-'.$nombre.uniqid()]);
        $racine->addTranslation(new CategoryTranslation($racine, 'en', 'Violin', 'violin-'.uniqid()));
        $enfant = CategoryFactory::createOne(['name' => 'Archets', 'slug' => 'archets-'.uniqid(), 'parent' => $racine]);
        $enfant->addTranslation(new CategoryTranslation($enfant, 'en', 'Bows', 'bows-'.uniqid()));
        for ($i = 0; $i < $nombre; ++$i) {
            $produit = ProductFactory::createOne(['name' => 'Archet '.$i.'-'.uniqid(), 'category' => $enfant, 'stock' => 3, 'isPublished' => true, 'createdAt' => new \DateTimeImmutable('-'.$i.' minutes')]);
            $produit->addTranslation(new ProductTranslation($produit, 'en', 'Bow '.$i, 'English text'));
        }
        static::getContainer()->get('doctrine')->getManager()->flush();
        static::getContainer()->get('doctrine')->getManager()->clear();
    }

    private function compterRequetes(string $chemin): int
    {
        $client = static::getClient();
        self::assertInstanceOf(KernelBrowser::class, $client);
        $client->enableProfiler();
        $client->request('GET', $chemin);
        self::assertResponseIsSuccessful();
        $profil = $client->getProfile();
        self::assertNotFalse($profil, 'Le profileur doit être actif pour compter les requêtes.');

        $collecteur = $profil->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collecteur);

        return $collecteur->getQueryCount();
    }

    /** @return iterable<string, array{string}> */
    public static function pagesProvider(): iterable
    {
        yield 'accueil en' => ['/en'];
        yield 'catalogue en' => ['/en/catalogue'];
        yield 'catégorie en' => ['/en/catalogue/@enfant'];
    }

    #[DataProvider('pagesProvider')]
    public function testLeNombreDeRequetesNeCroitPasAvecLeNombreDeProduits(string $chemin): void
    {
        $client = static::createClient();
        $this->creerProduits(3);
        $chemin = $this->resoudre($chemin);
        $petit = $this->compterRequetes($chemin);

        $this->creerProduits(12);
        $grand = $this->compterRequetes($chemin);

        self::assertGreaterThan(0, $petit);
        self::assertLessThanOrEqual(40, $grand, sprintf('%s : %d requêtes, seuil absolu dépassé.', $chemin, $grand));
        self::assertLessThanOrEqual($petit + 3, $grand, sprintf('%s : %d requêtes pour 3 produits contre %d pour 12 (N+1 ?).', $chemin, $petit, $grand));
        unset($client);
    }

    private function resoudre(string $chemin): string
    {
        if (!str_contains($chemin, '@enfant')) {
            return $chemin;
        }
        $categorie = static::getContainer()->get('doctrine')->getManager()->getRepository(\App\Entity\Category::class)->findOneBy(['name' => 'Archets']);
        $traduction = $categorie->getTranslation('en');

        return '/en/catalogue/'.$traduction->getSlug();
    }
}
