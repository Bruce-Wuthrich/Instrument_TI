<?php

declare(strict_types=1);

namespace App\RemoteEvent;

use App\Service\Payment\Stripe\StripeCheckoutCompletedHandler;
use App\Service\Payment\Stripe\StripeEventRecorder;
use App\Webhook\StripeRequestParser;
use Psr\Log\LoggerInterface;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Aiguillage des événements Stripe vérifiés (ADR 0010 §7), exécuté par le worker (`async`).
 * Seul `checkout.session.completed` agit ; tout autre type (dont `checkout.session.expired`) est enregistré
 * « ignoré » : l'expiration d'une session ne modifie pas la commande.
 */
#[AsRemoteEventConsumer('stripe')]
final class StripeWebhookConsumer implements ConsumerInterface
{
    public function __construct(
        private readonly StripeCheckoutCompletedHandler $completedHandler,
        private readonly StripeEventRecorder $recorder,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function consume(RemoteEvent $event): void
    {
        if (StripeRequestParser::EVENT_CHECKOUT_COMPLETED === $event->getName()) {
            $this->completedHandler->handle($event);

            return;
        }

        $this->recorder->recordIgnored($event->getId(), $event->getName());
        $this->logger->info('Événement Stripe non traité, ignoré.', ['event' => $event->getId(), 'type' => $event->getName()]);
    }
}
