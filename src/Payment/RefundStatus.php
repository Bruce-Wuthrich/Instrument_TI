<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Statut d'un remboursement chez la passerelle (valeurs de Stripe). Seul `succeeded` finalise un remboursement :
 * `pending` et `requires_action` sont des états intermédiaires à réconcilier, `failed` et `canceled` des échecs.
 */
enum RefundStatus: string
{
    case Succeeded = 'succeeded';
    case Pending = 'pending';
    case RequiresAction = 'requires_action';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /** Statut inconnu (nouvelle valeur de l'API) : traité comme intermédiaire, jamais comme un succès. */
    public static function fromProvider(string $status): self
    {
        return self::tryFrom($status) ?? self::Pending;
    }

    public function isSucceeded(): bool
    {
        return self::Succeeded === $this;
    }

    /** Remboursement créé mais pas encore terminé : ni succès ni échec. */
    public function isInProgress(): bool
    {
        return self::Pending === $this || self::RequiresAction === $this;
    }

    /** Échec définitif du remboursement (l'argent n'est pas rendu). */
    public function isFailure(): bool
    {
        return self::Failed === $this || self::Canceled === $this;
    }
}
