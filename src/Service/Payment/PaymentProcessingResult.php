<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Payment\PaymentStatus;
use Symfony\Component\Translation\TranslatableMessage;

/** Bilan du traitement d'une tentative de paiement par `PaymentProcessor`. */
final readonly class PaymentProcessingResult
{
    /**
     * @param bool                      $applied        la transition (pay / cancel) a été appliquée
     * @param bool                      $alreadyHandled la commande n'était plus en attente de paiement (idempotence)
     * @param bool                      $expired        le délai de paiement de la commande est dépassé (garde `pay`, ADR 0007)
     * @param list<TranslatableMessage> $messages       motifs (échec de paiement ou transition bloquée), à traduire à l'affichage
     * @param list<string>              $blockerCodes   codes des `TransitionBlocker` de la garde `pay`
     */
    public function __construct(
        public PaymentStatus $status,
        public bool $applied,
        public bool $alreadyHandled = false,
        public array $messages = [],
        public bool $expired = false,
        public array $blockerCodes = [],
    ) {
    }
}
