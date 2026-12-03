<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testLeStatutInitialEstCart(): void
    {
        $order = OrderFactory::createOne();

        self::assertSame(OrderStatus::Cart, $order->getStatus());
    }

    public function testAucunSetStatusPublic(): void
    {
        self::assertFalse(method_exists(Order::class, 'setStatus'), 'Le statut ne se change que par le workflow order_process.');
    }

    public function testLeTotalEstLaSommeExacteDesLignesEnCentimes(): void
    {
        $a = ProductFactory::createOne(['priceInCents' => 1999]);
        $b = ProductFactory::createOne(['priceInCents' => 1]);
        $c = ProductFactory::createOne(['priceInCents' => 10_001]);

        $order = OrderFactory::createOne(['lines' => [[$a, 3], [$b, 7], [$c, 1]]]);

        self::assertSame(5997 + 7 + 10_001, $order->getTotalInCents());
        self::assertIsInt($order->getTotalInCents());
        self::assertCount(3, $order->getItems());
    }

    public function testUneCommandeSansLigneAUnTotalNul(): void
    {
        self::assertSame(0, OrderFactory::createOne()->getTotalInCents());
    }

    public function testLesAdressesSontFigeesSansSetter(): void
    {
        foreach (['setShippingAddress', 'setBillingAddress'] as $setter) {
            self::assertFalse(method_exists(Order::class, $setter), sprintf('%s ne doit pas exister (adresses figées, ADR 0004).', $setter));
        }
    }
}
