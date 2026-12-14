<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Liste blanche des motifs d'échec ou d'indisponibilité d'un paiement (audit B2, ADR 0010) :
 * aucune chaîne venant d'une passerelle n'atteint jamais le traducteur.
 */
enum PaymentFailureReason: string
{
    case Declined = 'declined';
    case DeclinedGeneric = 'declined_generic';
    case TooLate = 'too_late';
    case AmountTooHigh = 'amount_too_high';
    case ProviderUnavailable = 'provider_unavailable';

    /** Clé de traduction (domaine `messages`). */
    public function translationKey(): string
    {
        return match ($this) {
            self::Declined => 'payment.declined',
            self::DeclinedGeneric => 'payment.declined_generic',
            self::TooLate => 'payment.unavailable.too_late',
            self::AmountTooHigh => 'payment.unavailable.amount_too_high',
            self::ProviderUnavailable => 'payment.unavailable.provider',
        };
    }
}
