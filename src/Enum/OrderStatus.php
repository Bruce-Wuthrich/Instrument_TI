<?php

declare(strict_types=1);

namespace App\Enum;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * États d'une commande ; les valeurs correspondent aux places du workflow `order_process`.
 */
enum OrderStatus: string implements TranslatableInterface
{
    case Cart = 'cart';
    case PendingPayment = 'pending_payment';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /** Libellé traduit pour la boutique (`order.status.<valeur>`) ; le back-office utilise `label()`. */
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('order.status.'.$this->value, [], 'messages', $locale);
    }

    /** Libellé français, réservé au back-office (resté en français). */
    public function label(): string
    {
        return match ($this) {
            self::Cart => 'Panier',
            self::PendingPayment => 'En attente de paiement',
            self::Paid => 'Payée',
            self::Shipped => 'Expédiée',
            self::Cancelled => 'Annulée',
            self::Refunded => 'Remboursée',
        };
    }
}
