<?php

declare(strict_types=1);

namespace App\Payment;

/** Refus ou panne d'une passerelle lors d'un remboursement ; `$code` est un code court non sensible. */
final class PaymentRefundException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly bool $transient = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('Remboursement impossible : '.$errorCode, 0, $previous);
    }
}
