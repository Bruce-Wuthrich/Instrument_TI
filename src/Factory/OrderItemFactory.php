<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\OrderItem;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique de lignes de commande : passe par `OrderItem::snapshotOf()` (copie nom, image
 * principale et prix du produit), sans contourner l'immuabilité de l'entité.
 *
 * @extends PersistentObjectFactory<OrderItem>
 */
final class OrderItemFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return OrderItem::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'order' => lazy(static fn () => OrderFactory::new()),
            'product' => lazy(static fn () => ProductFactory::new()),
            'quantity' => self::faker()->numberBetween(1, 3),
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(
            static fn (array $a): OrderItem => OrderItem::snapshotOf($a['order'], $a['product'], $a['quantity']),
        );
    }
}
