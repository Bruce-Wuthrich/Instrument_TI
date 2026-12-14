<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use App\Payment\RefundStatus;

/** Remboursement Stripe (identifiant `re_…` et statut), sans objet du SDK. */
final readonly class StripeRefund
{
    public function __construct(
        public string $id,
        public RefundStatus $status,
    ) {
    }
}
