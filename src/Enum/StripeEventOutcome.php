<?php

declare(strict_types=1);

namespace App\Enum;

/** Issue du traitement d'un événement Stripe (ADR 0010 §13). */
enum StripeEventOutcome: string
{
    case Applied = 'applied';
    case Ignored = 'ignored';
    case RefundPending = 'refund_pending';
    /** Remboursement créé, statut Stripe intermédiaire (`pending`, `requires_action`) : réconcilié par la tâche planifiée. */
    case RefundProcessing = 'refund_processing';
    case Refunded = 'refunded';
    case RefundFailed = 'refund_failed';
    /** Paiement sans commande de confiance (commande inconnue, session incohérente) : aucun remboursement automatique, traitement manuel. */
    case ManualReview = 'manual_review';

    /**
     * Issue finale pour le webhook : l'événement ne doit plus être retraité par une redélivrance (idempotence).
     * `refund_processing` n'est pas terminé, mais il est suivi par la réconciliation planifiée, pas par le webhook.
     */
    public function isFinal(): bool
    {
        return self::RefundPending !== $this;
    }
}
