<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/** Événement Stripe dont la signature a été vérifiée ; `$object` est `data.object` en tableau. */
final readonly class VerifiedStripeEvent
{
    /** @param array<string, mixed> $object */
    public function __construct(
        public string $id,
        public string $type,
        public bool $livemode,
        public int $created,
        public array $object,
    ) {
    }
}
