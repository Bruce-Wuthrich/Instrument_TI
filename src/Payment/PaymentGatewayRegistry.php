<?php

declare(strict_types=1);

namespace App\Payment;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Sélection de la passerelle (ADR 0010) : `active()` pour les nouveaux paiements, `for()` pour la passerelle
 * qui a encaissé une commande (remboursement). Le locator est paresseux : une passerelle n'est construite que si on la demande.
 */
final class PaymentGatewayRegistry
{
    public function __construct(
        #[AutowireLocator('app.payment_gateway')]
        private readonly ContainerInterface $gateways,
        #[Autowire('%app.payment_gateway%')]
        private readonly PaymentProvider $activeProvider,
    ) {
    }

    public function active(): PaymentGatewayInterface
    {
        return $this->for($this->activeProvider);
    }

    public function activeProvider(): PaymentProvider
    {
        return $this->activeProvider;
    }

    public function for(PaymentProvider $provider): PaymentGatewayInterface
    {
        if (!$this->gateways->has($provider->value)) {
            throw new \LogicException(sprintf('Aucune passerelle de paiement « %s » n\'est enregistrée.', $provider->value));
        }

        return $this->gateways->get($provider->value);
    }
}
