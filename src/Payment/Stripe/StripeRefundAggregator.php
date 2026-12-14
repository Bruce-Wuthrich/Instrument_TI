<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use App\Payment\RefundStatus;

/**
 * Agrégation des remboursements d'une intention de paiement (fonction pure, sans réseau).
 *
 * Seule la somme des remboursements `succeeded` décide du succès : ils doivent couvrir le montant encaissé.
 * `failed` / `canceled` ne comptent jamais. Sinon, s'il reste un remboursement en cours, l'état en cours le plus
 * prudent est renvoyé (`requires_action` avant `pending`) ; sinon c'est un échec (`failed`, ou `canceled` si seuls
 * des remboursements annulés expliquent l'échec).
 */
final class StripeRefundAggregator
{
    /**
     * État agrégé à partir de TOUS les remboursements de l'intention de paiement.
     *
     * @param list<array{id: string, status: RefundStatus, amount: int}> $refunds
     * @param int                                                        $received montant encaissé (`amount_received`)
     *
     * @return StripeRefund identifiant représentatif (vide s'il n'y a aucun remboursement) et statut agrégé
     */
    public static function aggregate(array $refunds, int $received): StripeRefund
    {
        $byStatus = [];
        foreach ($refunds as $refund) {
            $byStatus[$refund['status']->value][] = $refund;
        }
        foreach ($byStatus as &$group) {
            usort($group, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        }
        unset($group);

        $succeeded = $byStatus[RefundStatus::Succeeded->value] ?? [];
        $succeededSum = array_sum(array_column($succeeded, 'amount'));
        if ($received > 0 && $succeededSum >= $received) {
            return new StripeRefund($succeeded[0]['id'], RefundStatus::Succeeded);
        }

        foreach ([RefundStatus::RequiresAction, RefundStatus::Pending, RefundStatus::Failed, RefundStatus::Canceled] as $status) {
            if (isset($byStatus[$status->value])) {
                return new StripeRefund($byStatus[$status->value][0]['id'], $status);
            }
        }

        // Succès partiels seulement (ou aucun remboursement) : non couvert, donc échec.
        return new StripeRefund($succeeded[0]['id'] ?? '', RefundStatus::Failed);
    }

    /**
     * Remboursement existant à réutiliser avant d'en créer un : null si les remboursements non échoués (réussis +
     * en cours) ne couvrent pas le montant encaissé ; sinon l'état agrégé (succès ou en cours).
     *
     * @param list<array{id: string, status: RefundStatus, amount: int}> $refunds
     */
    public static function existing(array $refunds, int $received): ?StripeRefund
    {
        $alive = array_filter($refunds, static fn (array $r): bool => !$r['status']->isFailure());
        if ($received <= 0 || array_sum(array_column($alive, 'amount')) < $received) {
            return null;
        }

        return self::aggregate(array_values($alive), $received);
    }
}
