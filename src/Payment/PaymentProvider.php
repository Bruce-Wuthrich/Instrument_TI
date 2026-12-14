<?php

declare(strict_types=1);

namespace App\Payment;

/** Passerelle de paiement (ADR 0010). La valeur est celle de `APP_PAYMENT_GATEWAY` et de l'index des passerelles taguées. */
enum PaymentProvider: string
{
    case Fake = 'fake';
    case Stripe = 'stripe';
}
