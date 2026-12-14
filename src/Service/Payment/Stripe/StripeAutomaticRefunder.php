<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use App\Entity\StripeProcessedEvent;
use App\Enum\AutoRefundReason;
use App\Enum\StripeEventOutcome;
use App\Payment\RefundStatus;
use App\Payment\Stripe\StripeApi;
use App\Payment\Stripe\StripeApiException;
use App\Payment\Stripe\StripeConfigurationException;
use App\Service\Payment\OrderPaymentRefundedMailer;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Remboursement automatique d'un paiement Stripe qui ne peut pas être appliqué (ADR 0010 §8.3).
 *
 * À appeler HORS transaction (appel réseau), pour un événement `refund_pending`. Seul un remboursement `succeeded`
 * rend l'événement `refunded` ; `pending` / `requires_action` le rendent `refund_processing` (réconcilié par la tâche
 * planifiée), `failed` / `canceled` `refund_failed` (intervention manuelle). Clé d'idempotence
 * `refund-{payment_intent}` (dans `StripeApi`) : jamais deux remboursements du même paiement.
 * Les exceptions relancées ne portent jamais l'exception du SDK (corps HTTP) : seulement un code court.
 */
class StripeAutomaticRefunder
{
    public function __construct(
        private readonly StripeApi $stripe,
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderPaymentRefundedMailer $refundedMailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string   $orderId       valeur de la métadonnée `order_id` (UUID de la commande), identique au remboursement du back-office
     * @param int|null $amountInCents montant encaissé, pour l'email (null : non fiable)
     *
     * @throws \RuntimeException                     panne transitoire : Messenger réessaiera
     * @throws UnrecoverableMessageHandlingException refus définitif : traitement manuel chez Stripe
     */
    public function refund(StripeProcessedEvent $event, string $orderId, ?int $amountInCents): void
    {
        $paymentIntent = $event->getPaymentIntentId();
        $reason = $event->getRefundReason();
        if (null === $paymentIntent || null === $reason) {
            throw new UnrecoverableMessageHandlingException('Remboursement automatique sans intention de paiement ni motif.');
        }

        $context = [
            'order' => $orderId,
            'event' => $event->getEventId(),
            'session' => $event->getCheckoutSessionId(),
            'payment_intent' => $paymentIntent,
            'reason' => $reason->value,
        ];

        try {
            $refund = $this->stripe->refundPaymentIntent($paymentIntent, $orderId);
        } catch (StripeApiException $e) {
            if ($e->transient) {
                $this->logger->error('Remboursement Stripe automatique : panne transitoire, nouvel essai prévu.', $context + ['code' => $e->errorCode]);

                throw new \RuntimeException('Remboursement Stripe : panne transitoire ('.$e->errorCode.').');
            }

            $this->transition($event, [StripeEventOutcome::RefundPending], static fn () => $event->markRefundFailed());
            $this->logger->critical('Remboursement Stripe automatique refusé : traitement manuel nécessaire dans le tableau de bord Stripe.', $context + ['code' => $e->errorCode]);

            throw new UnrecoverableMessageHandlingException('Remboursement Stripe refusé ('.$e->errorCode.').');
        } catch (StripeConfigurationException) {
            // Clé absente ou refusée : réessayable après correction (`messenger:failed:retry`).
            $this->logger->error('Remboursement Stripe automatique impossible : clé STRIPE_SECRET_KEY non configurée.', $context);

            throw new \RuntimeException('Remboursement Stripe : configuration absente.');
        }

        if ($refund->status->isFailure()) {
            $this->transition($event, [StripeEventOutcome::RefundPending], static fn () => $event->markRefundFailed($refund->id, $refund->status));
            $this->logger->critical('Remboursement Stripe automatique en échec : traitement manuel nécessaire dans le tableau de bord Stripe.', $context + ['refund' => $refund->id, 'status' => $refund->status->value]);

            throw new UnrecoverableMessageHandlingException('Remboursement Stripe en échec ('.$refund->status->value.').');
        }

        if ($refund->status->isInProgress()) {
            // Ni succès ni échec : jamais `refunded` avant `succeeded`. Réconcilié par `StripeRefundReconciler`.
            if ($this->transition($event, [StripeEventOutcome::RefundPending], static fn () => $event->markRefundProcessing($refund->id, $refund->status))) {
                $this->logInProgress($refund->status, $context + ['refund' => $refund->id]);
            }

            return;
        }

        $this->complete($event, [StripeEventOutcome::RefundPending], $refund->id, $amountInCents);
    }

    /**
     * Rapproche un remboursement automatique `refund_processing` de l'état agrégé de TOUS les remboursements de
     * l'intention de paiement (lu hors transaction) : finalisé seulement si les remboursements `succeeded` couvrent
     * le montant encaissé ; sinon l'état en cours le plus prudent est conservé, ou l'échec enregistré (intervention).
     * Les mutations se font ensuite sous verrou, après revérification. Une panne laisse l'événement inchangé.
     *
     * @throws StripeApiException
     * @throws StripeConfigurationException
     */
    public function reconcile(StripeProcessedEvent $event): RefundStatus
    {
        $paymentIntent = $event->getPaymentIntentId();
        if (StripeEventOutcome::RefundProcessing !== $event->getOutcome() || null === $paymentIntent) {
            throw new \LogicException('Seul un remboursement en cours peut être réconcilié.');
        }

        // Hors transaction et hors verrou : appel réseau.
        $state = $this->stripe->retrieveRefundState($paymentIntent);
        $refundId = '' !== $state->id ? $state->id : (string) $event->getRefundId();
        $context = ['event' => $event->getEventId(), 'payment_intent' => $paymentIntent, 'refund' => $refundId, 'status' => $state->status->value];

        // Chaque mutation : verrou, relecture, revérification de l'issue `refund_processing` ; une passe concurrente
        // qui a déjà finalisé (ou fait échouer) l'événement l'emporte, sans second email.
        $processing = [StripeEventOutcome::RefundProcessing];
        if ($state->status->isSucceeded()) {
            $this->complete($event, $processing, $refundId, null);
        } elseif ($state->status->isFailure()) {
            if ($this->transition($event, $processing, static fn () => $event->markRefundFailed($refundId, $state->status))) {
                $this->logger->critical('Remboursement Stripe automatique en échec (remboursements réussis insuffisants) : traitement manuel nécessaire dans le tableau de bord Stripe.', $context);
            }
        } elseif ($this->transition($event, $processing, static fn () => $event->markRefundProcessing($refundId, $state->status))) {
            $this->logInProgress($state->status, $context);
        }

        return $state->status;
    }

    /**
     * Remboursement confirmé (`succeeded`) : état final, puis email au client (sauf commande introuvable). L'email
     * n'est envoyé que par la passe qui a effectivement fait passer l'événement à `refunded` (un seul email).
     *
     * @param list<StripeEventOutcome> $from issues attendues avant la mutation
     */
    private function complete(StripeProcessedEvent $event, array $from, string $refundId, ?int $amountInCents): void
    {
        if (!$this->transition($event, $from, static fn () => $event->markRefunded($refundId))) {
            $this->logger->info('Remboursement Stripe automatique déjà traité par une autre passe.', ['event' => $event->getEventId(), 'refund' => $refundId]);

            return;
        }
        $reason = $event->getRefundReason();
        $this->logger->warning('Paiement Stripe remboursé automatiquement.', ['event' => $event->getEventId(), 'payment_intent' => $event->getPaymentIntentId(), 'refund' => $refundId, 'reason' => $reason?->value]);

        $order = $event->getOrder();
        if (null === $order || null === $reason || AutoRefundReason::OrderNotFound === $reason) {
            return;
        }

        try {
            $this->refundedMailer->send($order, $reason, $amountInCents);
        } catch (\Throwable $e) {
            // Classe et code seulement : jamais l'objet exception (adresse du destinataire possible).
            $this->logger->error('Échec de l\'envoi de l\'email de remboursement automatique.', [
                'order' => $order->getId()->toRfc4122(),
                'class' => $e::class,
                'code' => $e->getCode(),
            ]);
        }
    }

    /**
     * Mutation atomique de l'événement : verrou pessimiste et relecture dans une transaction, mutation seulement si
     * l'issue relue fait partie de `$from`. Aucun appel réseau ici.
     *
     * @param list<StripeEventOutcome> $from
     *
     * @return bool vrai si la mutation a été appliquée par cet appel
     */
    private function transition(StripeProcessedEvent $event, array $from, callable $mutate): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($event, $from, $mutate): bool {
            $this->entityManager->refresh($event, LockMode::PESSIMISTIC_WRITE);
            if (!\in_array($event->getOutcome(), $from, true)) {
                return false;
            }
            $mutate();

            return true;
        });
    }

    /** @param array<string, mixed> $context */
    private function logInProgress(RefundStatus $status, array $context): void
    {
        if (RefundStatus::RequiresAction === $status) {
            $this->logger->warning('Remboursement Stripe automatique en attente d\'une action (requires_action) : à suivre dans le tableau de bord Stripe.', $context);

            return;
        }

        $this->logger->info('Remboursement Stripe automatique en cours (pending), réconcilié plus tard.', $context);
    }
}
