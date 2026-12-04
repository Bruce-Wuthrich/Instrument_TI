<?php

declare(strict_types=1);

namespace App\Payment;

/** Issue d'une tentative de paiement, indépendante du fournisseur. */
enum PaymentStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
