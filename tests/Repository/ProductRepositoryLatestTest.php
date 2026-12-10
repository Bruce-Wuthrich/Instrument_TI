<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Product;
use App\Factory\ProductFactory;
use App\Repository\ProductRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Non-régression : la limite de `findLatest()` doit porter sur les produits, pas sur les lignes SQL jointes. */
final class ProductRepositoryLatestTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function creerProduits(int $total, int $rares): void
    {
        $traductions = [];
        foreach (['en', 'es', 'nl'] as $locale) {
            $traductions[$locale] = ['name' => 'Nom '.$locale, 'description' => 'Description '.$locale];
        }
        for ($i = 0; $i < $total; ++$i) {
            $fabrique = ProductFactory::new(['translations' => $traductions])->withImages(3);
            ($i < $rares ? $fabrique->rare() : $fabrique)->create();
        }
    }

    public function testFindLatestRenvoieExactementLaLimiteAvecCollectionsCompletes(): void
    {
        self::bootKernel();
        $this->creerProduits(12, 0);
        $repo = self::getContainer()->get(ProductRepository::class);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $resultat = $repo->findLatest(5);

        self::assertCount(5, $resultat);
        $ids = array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), $resultat);
        self::assertCount(5, array_unique($ids));

        $attendus = $repo->findAll();
        usort($attendus, static fn (Product $a, Product $b): int => [$b->getCreatedAt(), $b->getId()->toRfc4122()] <=> [$a->getCreatedAt(), $a->getId()->toRfc4122()]);
        self::assertSame(
            array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), array_slice($attendus, 0, 5)),
            $ids,
        );

        foreach ($resultat as $produit) {
            self::assertCount(3, $produit->getImages());
            self::assertCount(3, $produit->getTranslations());
        }
    }

    public function testFindLatestRareOnly(): void
    {
        self::bootKernel();
        $this->creerProduits(10, 6);
        $repo = self::getContainer()->get(ProductRepository::class);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $resultat = $repo->findLatest(4, rareOnly: true);

        self::assertCount(4, $resultat);
        foreach ($resultat as $produit) {
            self::assertTrue($produit->isRare());
            self::assertCount(3, $produit->getImages());
            self::assertCount(3, $produit->getTranslations());
        }
    }
}
