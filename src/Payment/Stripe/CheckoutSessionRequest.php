<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/** Paramètres applicatifs d'une session Checkout (aucun type du SDK), testables sans réseau. */
final readonly class CheckoutSessionRequest
{
    /**
     * @param list<CheckoutLineItem> $lines
     * @param int                    $expiresAt horodatage Unix d'expiration de la session
     * @param string                 $instance  identifiant d'instance de l'application (métadonnée `app_instance`)
     */
    public function __construct(
        public string $orderId,
        public string $customerEmail,
        public string $locale,
        public string $currency,
        public array $lines,
        public int $expiresAt,
        public string $successUrl,
        public string $cancelUrl,
        public string $instance = '',
    ) {
    }

    public function totalInCents(): int
    {
        $total = 0;
        foreach ($this->lines as $line) {
            $total += $line->unitAmountInCents * $line->quantity;
        }

        return $total;
    }
}
