<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Payment\PaymentProvider;

/** Paiement encaissé à appliquer à une commande. */
final readonly class PaymentCapture
{
    public function __construct(
        public PaymentProvider $provider,
        public string $reference,
        public ?string $stripeCheckoutSessionId = null,
    ) {
    }
}
