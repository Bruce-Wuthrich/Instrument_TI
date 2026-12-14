<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/**
 * Erreur de l'API Stripe, réduite à un code court non sensible : jamais le corps HTTP ni l'objet du SDK.
 * `$transient` : panne réseau, 5xx ou limitation de débit (réessayer a un sens).
 */
final class StripeApiException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly bool $transient = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('Erreur Stripe : '.$errorCode, 0, $previous);
    }
}
