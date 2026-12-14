<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/** Ligne d'une session Checkout : copie d'une ligne de commande (instantané), montants en centimes. */
final readonly class CheckoutLineItem
{
    public function __construct(
        public string $name,
        public int $unitAmountInCents,
        public int $quantity,
    ) {
    }
}
