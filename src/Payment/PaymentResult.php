<?php

declare(strict_types=1);

namespace App\Payment;

/** Résultat typé renvoyé par une passerelle : succès (avec référence), échec (avec motif de la liste blanche) ou abandon. */
final readonly class PaymentResult
{
    private function __construct(
        public PaymentStatus $status,
        public ?string $reference = null,
        public ?PaymentFailureReason $reason = null,
    ) {
    }

    public static function success(string $reference): self
    {
        return new self(PaymentStatus::Succeeded, reference: $reference);
    }

    public static function failure(PaymentFailureReason $reason): self
    {
        return new self(PaymentStatus::Failed, reason: $reason);
    }

    public static function cancelled(): self
    {
        return new self(PaymentStatus::Cancelled);
    }
}
