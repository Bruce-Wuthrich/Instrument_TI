<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\OrderItem;
use App\Service\Checkout\OrderImageArchiver;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique de lignes de commande : passe par `OrderItem::snapshotOf()` (copie nom, prix et image principale archivée), sans contourner l'immuabilité de l'entité.
 *
 * @extends PersistentObjectFactory<OrderItem>
 */
final class OrderItemFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return OrderItem::class;
    }

    public function __construct(private readonly OrderImageArchiver $imageArchiver)
    {
        parent::__construct();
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
            fn (array $a): OrderItem => OrderItem::snapshotOf($a['order'], $a['product'], $a['quantity'], $this->imageArchiver->archiveMainImage($a['product'])),
        );
    }
}
