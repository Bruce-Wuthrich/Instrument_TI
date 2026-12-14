<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Interrupteur du paiement factice : si `app.fake_payment_enabled` est faux (APP_FAKE_PAYMENT_ENABLED=0)
 * ou si la passerelle active n'est pas `fake` (Stripe : un client ne doit pas pouvoir « simuler un succès »),
 * les routes `app_fake_payment*` répondent 404, avant même l'authentification (ADR 0010, §6).
 */
final class FakePaymentSwitchListener
{
    public function __construct(
        #[Autowire('%app.fake_payment_enabled%')]
        private readonly bool $enabled,
        private readonly PaymentGatewayRegistry $registry,
    ) {
    }

    // Priorité 20 : après le routeur (32), avant le pare-feu (8).
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || ($this->enabled && PaymentProvider::Fake === $this->registry->activeProvider())) {
            return;
        }

        if (str_starts_with((string) $event->getRequest()->attributes->get('_route'), 'app_fake_payment')) {
            throw new NotFoundHttpException('Le paiement factice est désactivé ou inactif.');
        }
    }
}
