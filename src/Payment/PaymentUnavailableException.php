<?php

declare(strict_types=1);

namespace App\Payment;

/** Paiement impossible maintenant ; le motif appartient à la liste blanche `PaymentFailureReason`. */
final class PaymentUnavailableException extends \RuntimeException
{
    public function __construct(public readonly PaymentFailureReason $reason, ?\Throwable $previous = null)
    {
        parent::__construct('Paiement indisponible : '.$reason->value, 0, $previous);
    }
}
