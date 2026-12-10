<?php

declare(strict_types=1);

namespace App\Payment;

/** Résultat typé renvoyé par une passerelle : succès (avec référence), échec (avec motif) ou abandon.
 * Le motif est une clé de traduction (domaine `messages`), affichée telle quelle si elle est inconnue (message d'une passerelle externe). */
final readonly class PaymentResult
{
    private function __construct(
        public PaymentStatus $status,
        public ?string $reference = null,
        public ?string $reason = null,
    ) {
    }

    public static function success(string $reference): self
    {
        return new self(PaymentStatus::Succeeded, reference: $reference);
    }

    public static function failure(string $reason): self
    {
        return new self(PaymentStatus::Failed, reason: $reason);
    }

    public static function cancelled(): self
    {
        return new self(PaymentStatus::Cancelled);
    }
}
