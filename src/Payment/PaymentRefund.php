<?php

declare(strict_types=1);

namespace App\Payment;

/** Remboursement demandé à une passerelle : référence et statut (seul `succeeded` permet la transition `refund`). */
final readonly class PaymentRefund
{
    public function __construct(
        public string $reference,
        public RefundStatus $status,
    ) {
    }
}
