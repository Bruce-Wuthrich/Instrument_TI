<?php

declare(strict_types=1);

namespace App\Enum;

/** Motif d'un remboursement automatique d'un paiement qui ne peut pas être appliqué (ADR 0010 §8). */
enum AutoRefundReason: string
{
    case Expired = 'expired';
    case OrderCancelled = 'order_cancelled';
    case OutOfStock = 'out_of_stock';
    case AlreadyPaid = 'already_paid';
    case AmountMismatch = 'amount_mismatch';
    case OrderNotFound = 'order_not_found';
}
