<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class ProductDecreaseStockTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testDecrementNominal(): void
    {
        $p = ProductFactory::createOne(['stock' => 5]);

        $p->decreaseStock(2);

        self::assertSame(3, $p->getStock());
    }

    public function testDecrementDuStockEntierEstAutorise(): void
    {
        $p = ProductFactory::createOne(['stock' => 4]);

        $p->decreaseStock(4);

        self::assertSame(0, $p->getStock());
    }

    public function testQuantiteNulleRefusee(): void
    {
        $p = ProductFactory::createOne(['stock' => 4]);

        $this->expectException(\DomainException::class);
        try {
            $p->decreaseStock(0);
        } finally {
            self::assertSame(4, $p->getStock(), 'Le stock ne doit pas bouger après un refus.');
        }
    }

    public function testQuantiteNegativeRefusee(): void
    {
        $p = ProductFactory::createOne(['stock' => 4]);

        $this->expectException(\DomainException::class);
        try {
            $p->decreaseStock(-1);
        } finally {
            self::assertSame(4, $p->getStock(), 'Un décrément négatif ne doit pas augmenter le stock.');
        }
    }

    public function testQuantiteSuperieureAuStockRefusee(): void
    {
        $p = ProductFactory::createOne(['stock' => 2]);

        $this->expectException(\DomainException::class);
        try {
            $p->decreaseStock(3);
        } finally {
            self::assertSame(2, $p->getStock(), 'Le stock ne doit jamais devenir négatif.');
        }
    }
}
