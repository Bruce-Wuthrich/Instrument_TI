<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique de commandes. Le statut reste `cart` (initial) : aucune transition n'est forcée,
 * le workflow `order_process` n'existant pas encore. Les lignes sont de vrais snapshots
 * (`OrderItem::snapshotOf`) ; `lines` est une liste de paires [Product, quantité].
 *
 * @extends PersistentObjectFactory<Order>
 */
final class OrderFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Order::class;
    }

    /**
     * @param list<array{0: Product, 1: int}> $lines
     */
    public function withLines(array $lines): static
    {
        return $this->with(['lines' => $lines]);
    }

    protected function defaults(): array|callable
    {
        return [
            'customer' => lazy(static fn () => UserFactory::new()),
            'shippingAddress' => PostalAddressFactory::new(),
            'billingAddress' => null,
            'lines' => [],
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $a): Order {
            // Adresse de facturation = copie de la livraison si non précisée (ADR 0004).
            $order = new Order($a['customer'], $a['shippingAddress'], $a['billingAddress'] ?? $a['shippingAddress']);
            foreach ($a['lines'] as [$product, $quantity]) {
                OrderItem::snapshotOf($order, $product, $quantity);
            }

            return $order;
        });
    }
}
