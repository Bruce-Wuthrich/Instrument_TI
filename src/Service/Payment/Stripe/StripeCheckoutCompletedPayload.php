<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use Symfony\Component\RemoteEvent\RemoteEvent;

/** Charge utile réduite de `checkout.session.completed`, telle que produite par `StripeRequestParser` (ADR 0010 §7). */
final readonly class StripeCheckoutCompletedPayload
{
    public function __construct(
        public string $eventId,
        public bool $livemode,
        public ?string $sessionId,
        public ?string $mode,
        public ?string $paymentStatus,
        public ?int $amountTotal,
        public ?string $currency,
        public ?string $clientReferenceId,
        public ?string $metadataOrderId,
        public ?string $paymentIntent,
        public ?string $metadataInstance = null,
    ) {
    }

    public static function fromRemoteEvent(RemoteEvent $event): self
    {
        $p = $event->getPayload();

        return new self(
            $event->getId(),
            true === ($p['livemode'] ?? false),
            self::string($p['session_id'] ?? null),
            self::string($p['mode'] ?? null),
            self::string($p['payment_status'] ?? null),
            \is_int($p['amount_total'] ?? null) ? $p['amount_total'] : null,
            self::string($p['currency'] ?? null),
            self::string($p['client_reference_id'] ?? null),
            self::string($p['metadata_order_id'] ?? null),
            self::string($p['payment_intent'] ?? null),
            self::string($p['metadata_instance'] ?? null),
        );
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
