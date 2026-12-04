<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Product;

/** Ligne de panier résolue : produit, quantité et sous-total en centimes (`int`). */
final readonly class CartLine
{
    public int $subtotalInCents;

    public function __construct(
        public Product $product,
        public int $quantity,
    ) {
        $this->subtotalInCents = $product->getPriceInCents() * $quantity;
    }
}
