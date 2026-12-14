<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use App\Entity\Order;
use App\Entity\StripeProcessedEvent;
use App\Enum\AutoRefundReason;
use App\Enum\OrderStatus;
use App\Enum\StripeEventOutcome;
use App\Payment\PaymentProvider;
use App\Payment\Stripe\StripeApi;
use App\Payment\Stripe\StripeApiException;
use App\Payment\Stripe\StripeConfigurationException;
use App\Payment\Stripe\StripeInstance;
use App\Repository\StripeProcessedEventRepository;
use App\Service\Payment\OrderConfirmationMailer;
use App\Service\Payment\PaymentApplier;
use App\Service\Payment\PaymentCapture;
use App\Webhook\StripeRequestParser;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Traitement de `checkout.session.completed` (ADR 0010 §8), exécuté par le worker.
 *
 * Une transaction (verrou de la commande puis des produits, recherche ou insertion de l'événement, application
 * du paiement par `PaymentApplier`), puis, APRÈS le commit : email de confirmation ou remboursement automatique.
 * Idempotent : un événement déjà traité (redélivrance Stripe, réessai Messenger) ne fait rien ; un événement
 * resté `refund_pending` reprend directement au remboursement.
 */
class StripeCheckoutCompletedHandler
{
    private const CURRENCY = 'eur';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StripeProcessedEventRepository $events,
        private readonly StripeEventRecorder $recorder,
        private readonly PaymentApplier $applier,
        private readonly OrderConfirmationMailer $confirmationMailer,
        private readonly StripeAutomaticRefunder $refunder,
        private readonly StripeInstance $instance,
        private readonly StripeApi $stripe,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(RemoteEvent $event): void
    {
        $p = StripeCheckoutCompletedPayload::fromRemoteEvent($event);
        $type = StripeRequestParser::EVENT_CHECKOUT_COMPLETED;
        $log = ['event' => $p->eventId, 'session' => $p->sessionId, 'payment_intent' => $p->paymentIntent];

        // 8.1 — contrôles sans base de données.
        if ($p->livemode) {
            $this->logger->error('Événement Stripe en mode production ignoré (mode test seulement).', $log);
            $this->recorder->recordIgnored($p->eventId, $type, $p->sessionId, $p->paymentIntent);

            return;
        }

        if (null === $p->metadataOrderId) {
            $this->logger->warning('Session Stripe non créée par l\'application (sans métadonnée de commande), ignorée.', $log);
            $this->recorder->recordIgnored($p->eventId, $type, $p->sessionId, $p->paymentIntent);

            return;
        }

        // Instance : le compte Stripe de test peut être partagé entre environnements ; un événement d'une autre
        // instance (ou sans identifiant) n'est jamais traité ni remboursé ici (ADR 0010, révision 1, P1).
        if ($p->metadataInstance !== $this->instance->id()) {
            $this->logger->info('Session Stripe d\'une autre instance (ou sans identifiant d\'instance), ignorée.', $log + ['order' => $p->metadataOrderId]);
            $this->recorder->recordIgnored($p->eventId, $type, $p->sessionId, $p->paymentIntent);

            return;
        }

        if ('payment' !== $p->mode || 'paid' !== $p->paymentStatus || null === $p->paymentIntent || null === $p->sessionId || null === $p->amountTotal) {
            $this->logger->warning('Session Stripe non payée ou incomplète, ignorée.', $log + ['order' => $p->metadataOrderId, 'payment_status' => $p->paymentStatus]);
            $this->recorder->recordIgnored($p->eventId, $type, $p->sessionId, $p->paymentIntent);

            return;
        }

        $orderUuid = Uuid::isValid($p->metadataOrderId) ? Uuid::fromString($p->metadataOrderId) : null;
        // Session incohérente (UUID invalide ou référence différente) : la commande n'est ni lue ni modifiée, et aucun
        // remboursement automatique n'est tenté (traitement manuel, état `manual_review`).
        $trustedOrderUuid = $orderUuid instanceof UuidV7 && $p->clientReferenceId === $p->metadataOrderId ? $orderUuid : null;

        // Session Stripe de la commande avant le paiement, relevée sous verrou (P5) : `recordPayment()` la remplace.
        $previousSession = null;

        try {
            $handled = $this->entityManager->wrapInTransaction(
                function () use ($p, $trustedOrderUuid, &$previousSession): ?StripeProcessedEvent {
                    return $this->decide($p, $trustedOrderUuid, $previousSession);
                },
            );
        } catch (\Throwable $e) {
            // Rollback : aucun email ne doit rester mémorisé pour une commande non encaissée.
            $this->confirmationMailer->reset();

            throw $e;
        }

        if (null === $handled) {
            return;
        }

        if (StripeEventOutcome::Applied === $handled->getOutcome()) {
            $this->logger->info('Paiement Stripe appliqué à la commande.', $log + ['order' => $p->metadataOrderId]);
            // Après le commit seulement.
            $this->confirmationMailer->sendPending();
            $this->expireSupersededSession($previousSession, (string) $p->sessionId, $p->metadataOrderId);

            return;
        }

        if (StripeEventOutcome::ManualReview === $handled->getOutcome()) {
            // Aucun remboursement automatique sans commande de confiance : l'argent reste à traiter à la main.
            $this->logger->critical('Paiement Stripe sans commande de confiance : traitement manuel nécessaire dans le tableau de bord Stripe.', $log + [
                'order' => substr($p->metadataOrderId, 0, 64),
                'reason' => $handled->getRefundReason()?->value,
            ]);

            return;
        }

        if (StripeEventOutcome::RefundPending === $handled->getOutcome()) {
            $this->refunder->refund($handled, substr($p->metadataOrderId, 0, 64), self::CURRENCY === $p->currency ? $p->amountTotal : null);
        }
    }

    /**
     * @param UuidV7|null $orderUuid       commande de confiance ; null si la session est incohérente (motif `amount_mismatch`)
     * @param string|null $previousSession reçoit la session Stripe que la commande portait avant l'application du paiement
     *
     * @return StripeProcessedEvent|null l'événement à suivre (appliqué ou à rembourser), null s'il n'y a plus rien à faire
     */
    private function decide(StripeCheckoutCompletedPayload $p, ?UuidV7 $orderUuid, ?string &$previousSession): ?StripeProcessedEvent
    {
        $paymentIntent = (string) $p->paymentIntent;
        $sessionId = (string) $p->sessionId;
        $order = null;

        if (null !== $orderUuid) {
            // Première lecture de la transaction : un verrou, pour que la recherche de l'événement qui suit
            // voie les événements validés par une livraison concurrente (pas d'instantané antérieur au verrou).
            $order = $this->entityManager->find(Order::class, $orderUuid, LockMode::PESSIMISTIC_WRITE);
            if ($order instanceof Order) {
                $this->applier->lockOrderAndProducts($order);
            } else {
                $order = null;
            }
        }

        $existing = $this->events->findOneByEventId($p->eventId);
        if (null !== $existing) {
            return StripeEventOutcome::RefundPending === $existing->getOutcome() ? $existing : null;
        }

        $event = (new StripeProcessedEvent($p->eventId, StripeRequestParser::EVENT_CHECKOUT_COMPLETED, $order, StripeEventOutcome::Ignored))
            ->withStripeReferences($sessionId, $paymentIntent);
        $this->entityManager->persist($event);
        $log = ['event' => $p->eventId, 'session' => $sessionId, 'payment_intent' => $paymentIntent, 'order' => $p->metadataOrderId];

        if (null === $orderUuid) {
            return $event->markManualReview(AutoRefundReason::AmountMismatch);
        }

        if (null === $order) {
            return $event->markManualReview(AutoRefundReason::OrderNotFound);
        }

        if (strtolower($order->getCurrency()) !== $p->currency || $order->getTotalInCents() !== $p->amountTotal) {
            return $event->markRefundPending(AutoRefundReason::AmountMismatch);
        }

        // Même paiement déjà appliqué : jamais remboursé.
        if (\in_array($order->getStatus(), [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Refunded], true)
            && $order->getPaymentReference() === $paymentIntent) {
            $this->logger->info('Paiement Stripe déjà appliqué à la commande, événement ignoré.', $log);

            return null;
        }

        $previousSession = $order->getStripeCheckoutSessionId();
        $result = $this->applier->apply($order, new PaymentCapture(PaymentProvider::Stripe, $paymentIntent, $sessionId));

        if ($result->applied) {
            return $event->markApplied();
        }

        if ($result->alreadyHandled) {
            return $event->markRefundPending(OrderStatus::Cancelled === $order->getStatus() ? AutoRefundReason::OrderCancelled : AutoRefundReason::AlreadyPaid);
        }

        return $event->markRefundPending($result->expired ? AutoRefundReason::Expired : AutoRefundReason::OutOfStock);
    }

    /**
     * Expire au mieux une autre session Checkout encore ouverte de la commande payée (P5) : le client ne doit pas
     * pouvoir la payer une seconde fois (un tel paiement serait de toute façon remboursé automatiquement).
     */
    private function expireSupersededSession(?string $previousSession, string $paidSession, string $orderId): void
    {
        if (null === $previousSession || $previousSession === $paidSession) {
            return;
        }

        try {
            $this->stripe->expireCheckoutSession($previousSession);
        } catch (StripeApiException $e) {
            $this->logger->info('Expiration de l\'ancienne session Stripe impossible (déjà terminée ou panne).', ['order' => substr($orderId, 0, 64), 'session' => $previousSession, 'code' => $e->errorCode]);
        } catch (StripeConfigurationException) {
            $this->logger->warning('Expiration de l\'ancienne session Stripe impossible : configuration invalide.', ['order' => substr($orderId, 0, 64), 'session' => $previousSession]);
        }
    }
}
