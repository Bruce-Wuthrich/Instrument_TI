<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Payment\PaymentStatus;

/** Bilan du traitement d'une tentative de paiement par `PaymentProcessor`. */
final readonly class PaymentProcessingResult
{
    /**
     * @param bool         $applied        la transition (pay / cancel) a été appliquée
     * @param bool         $alreadyHandled la commande n'était plus en attente de paiement (idempotence)
     * @param list<string> $messages       motifs (échec de paiement ou transition bloquée)
     */
    public function __construct(
        public PaymentStatus $status,
        public bool $applied,
        public bool $alreadyHandled = false,
        public array $messages = [],
    ) {
    }
}
