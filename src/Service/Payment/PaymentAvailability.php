<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Le paiement en ligne est-il proposé ? Oui avec Stripe, ou avec la passerelle factice si APP_FAKE_PAYMENT_ENABLED est vrai.
 * Exposée à Twig sous le nom `payment_available` (remplace `fake_payment_enabled`).
 */
final class PaymentAvailability
{
    public function __construct(
        private readonly PaymentGatewayRegistry $registry,
        #[Autowire('%app.fake_payment_enabled%')]
        private readonly bool $fakePaymentEnabled,
    ) {
    }

    public function isAvailable(): bool
    {
        return match ($this->registry->activeProvider()) {
            PaymentProvider::Stripe => true,
            PaymentProvider::Fake => $this->fakePaymentEnabled,
        };
    }
}
