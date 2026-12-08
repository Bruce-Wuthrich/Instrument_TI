<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductImage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Audit A6 : bornes hautes des champs entiers (stock, positions SMALLINT). */
final class BornesTest extends KernelTestCase
{
    private function violations(object $objet, string $propriete): int
    {
        return \count(self::getContainer()->get(ValidatorInterface::class)->validateProperty($objet, $propriete));
    }

    public function testStockPlafonneAUnMillion(): void
    {
        $produit = new Product('Violon', 'Description', 1000, null);

        self::assertSame(0, $this->violations($produit->setStock(1_000_000), 'stock'));
        self::assertSame(1, $this->violations($produit->setStock(1_000_001), 'stock'));
        self::assertSame(1, $this->violations($produit->setStock(-1), 'stock'));
    }

    public function testPositionDeLImageLimiteeAuSmallint(): void
    {
        $image = new ProductImage(new Product('Violon', 'Description', 1000, null));

        self::assertSame(0, $this->violations($image->setPosition(32767), 'position'));
        self::assertSame(1, $this->violations($image->setPosition(32768), 'position'));
    }

    public function testPositionDeLaCategorieLimiteeAuSmallint(): void
    {
        $categorie = new Category('Violon', 'violon');

        self::assertSame(0, $this->violations($categorie->setPosition(32767), 'position'));
        self::assertSame(1, $this->violations($categorie->setPosition(32768), 'position'));
    }
}
