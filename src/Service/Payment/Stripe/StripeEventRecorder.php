<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use App\Entity\StripeProcessedEvent;
use App\Enum\StripeEventOutcome;
use App\Repository\StripeProcessedEventRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/** Enregistre un événement Stripe ignoré (sans commande, donc sans verrou) ; idempotent par `event_id`. */
class StripeEventRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StripeProcessedEventRepository $events,
    ) {
    }

    public function recordIgnored(string $eventId, string $eventType, ?string $sessionId = null, ?string $paymentIntentId = null): void
    {
        if (null !== $this->events->findOneByEventId($eventId)) {
            return;
        }

        $this->entityManager->persist(
            (new StripeProcessedEvent($eventId, substr($eventType, 0, 100), null, StripeEventOutcome::Ignored))
                ->withStripeReferences($sessionId, $paymentIntentId),
        );

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Livraison simultanée du même événement : déjà enregistré, rien à faire (l'EntityManager est fermé ensuite).
        }
    }
}
