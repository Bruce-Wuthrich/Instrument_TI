<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\OrderItem;
use App\Factory\OrderFactory;
use App\Factory\OrderItemFactory;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderItemTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testAucuneMethodePubliqueNeModifieLaLigne(): void
    {
        $setters = [];
        foreach ((new \ReflectionClass(OrderItem::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (str_starts_with($method->getName(), 'set')) {
                $setters[] = $method->getName();
            }
        }

        self::assertSame([], $setters, 'OrderItem est un snapshot immuable : aucun setter public n\'est permis.');
    }

    public function testToutesLesProprietesSontEnLectureSeule(): void
    {
        foreach ((new \ReflectionClass(OrderItem::class))->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), sprintf('La propriété « %s » doit être readonly.', $property->getName()));
        }
    }

    public function testTotalDeLigneEnCentimes(): void
    {
        $product = ProductFactory::createOne(['priceInCents' => 1999]);
        $item = OrderItemFactory::createOne(['order' => OrderFactory::createOne(), 'product' => $product, 'quantity' => 3]);

        self::assertSame(5997, $item->getLineTotalInCents(), 'Le total de ligne doit être un entier exact en centimes.');
        self::assertIsInt($item->getLineTotalInCents());
    }

    public function testLeSnapshotResteFigeQuandLeProduitChange(): void
    {
        $product = ProductFactory::createOne(['name' => 'Violon d\'étude', 'priceInCents' => 32000, 'imagesCount' => 1]);
        $order = OrderFactory::createOne(['lines' => [[$product, 2]]]);
        $imageAvant = $product->getMainImage()?->getImageFilename();

        $product->setName('Violon rebaptisé')->setPriceInCents(99900);
        self::getContainer()->get('doctrine')->getManager()->flush();

        $item = $order->getItems()->first();
        self::assertSame('Violon d\'étude', $item->getProductName(), 'Le nom doit rester celui de l\'achat.');
        self::assertSame(32000, $item->getUnitPriceInCents(), 'Le prix unitaire doit rester celui de l\'achat.');
        self::assertNotNull($imageAvant);
        $copie = $item->getProductImage();
        self::assertNotNull($copie, 'L\'image principale doit être archivée à l\'achat.');
        self::assertNotSame($imageAvant, $copie, 'La ligne pointe vers la copie archivée, pas vers le fichier du catalogue.');
        self::assertSame(64000, $order->getTotalInCents());
    }
}
