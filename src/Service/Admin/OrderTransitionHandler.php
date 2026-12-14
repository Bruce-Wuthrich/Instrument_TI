<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use App\Payment\PaymentRefund;
use App\Payment\PaymentRefundException;
use App\Payment\RefundStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Transitions de commande déclenchées depuis le back-office, uniquement via le workflow `order_process`.
 *
 * Seules `ship`, `refund` et `cancel` sont autorisées : `pay` relève du `PaymentProcessor` (stock, email,
 * verrous) et `checkout` du passage en caisse. Le remboursement ne remet PAS le stock en vente.
 */
class OrderTransitionHandler
{
    private const string REFUNDED_NOT_RECORDED_MESSAGE = 'Le paiement a été remboursé chez le prestataire, mais la commande n\'a pas pu être mise à jour : relancez le remboursement pour la mettre à jour (aucun second remboursement ne sera effectué).';

    public const string REFUND_IN_PROGRESS_MESSAGE = 'Remboursement demandé au prestataire, pas encore confirmé (statut « %s ») : la commande reste payée et passera à « Remboursée » dès la confirmation (vérification planifiée toutes les 15 minutes).';

    /** @var array<string, string> transition => message de succès */
    public const TRANSITIONS = [
        'ship' => 'La commande a été marquée comme expédiée.',
        'refund' => 'La commande a été remboursée (le stock n\'est pas remis en vente automatiquement).',
        'cancel' => 'La commande a été annulée.',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly AdminAuditLogger $auditLogger,
        private readonly PaymentGatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return string message de succès
     *
     * @throws OrderTransitionException transition non autorisée ou impossible dans l'état actuel
     */
    public function apply(Order $order, string $transition): string
    {
        if (!isset(self::TRANSITIONS[$transition])) {
            throw new OrderTransitionException('Cette transition n\'est pas disponible depuis le back-office.');
        }

        // Remboursement : appel à la passerelle HORS transaction (réseau) ; un refus laisse la commande inchangée (A10).
        $refundReference = null;
        $refund = null;
        if ('refund' === $transition) {
            if (!$this->orderProcessStateMachine->can($order, 'refund')) {
                throw new OrderTransitionException(sprintf('Transition impossible : la commande est actuellement « %s ».', $order->getStatus()->label()));
            }

            $provider = $order->getPaymentProvider();
            if (null === $provider) {
                throw new OrderTransitionException('Moyen de paiement inconnu : remboursement impossible.');
            }

            try {
                $refund = $this->gateways->for($provider)->refund($order);
            } catch (PaymentRefundException $e) {
                throw new OrderTransitionException(sprintf('Le remboursement a été refusé par la passerelle (code %s) : la commande n\'a pas été modifiée.', $e->errorCode));
            }
            $refundReference = $refund->reference;

            // Statut intermédiaire (`pending`, `requires_action`) : jamais « Remboursée » avant `succeeded`.
            if (!$refund->status->isSucceeded()) {
                return $this->recordRefundInProgress($order, $refund);
            }
        }

        // Pas d'exception dans la transaction (elle fermerait l'EntityManager) : l'échec est renvoyé.
        $from = null;
        try {
            $error = $this->entityManager->wrapInTransaction(function () use ($order, $transition, $refund, &$from): ?string {
                // Verrou et relecture : le statut réel peut avoir changé (paiement concurrent).
                $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

                if (!$this->orderProcessStateMachine->can($order, $transition)) {
                    return sprintf('Transition impossible : la commande est actuellement « %s ».', $order->getStatus()->label());
                }

                $from = $order->getStatus();
                if (null !== $refund) {
                    $order->recordRefund($refund->reference, $refund->status);
                }
                $this->orderProcessStateMachine->apply($order, $transition);

                return null;
            });
        } catch (\Throwable $e) {
            $this->logRefundNotRecorded($order, $refundReference, $e::class);
            if (null !== $refundReference) {
                throw new OrderTransitionException(self::REFUNDED_NOT_RECORDED_MESSAGE);
            }

            throw $e;
        }

        if (null !== $error) {
            if (null !== $refundReference && OrderStatus::Refunded !== $order->getStatus()) {
                // Remboursé chez le prestataire mais transition impossible sous verrou (paiement concurrent, statut changé).
                $this->logRefundNotRecorded($order, $refundReference, 'transition_blocked');

                throw new OrderTransitionException(self::REFUNDED_NOT_RECORDED_MESSAGE);
            }

            throw new OrderTransitionException($error);
        }

        if ('cancel' === $transition && null !== $order->getStripeCheckoutSessionId()) {
            // Au mieux, après le commit : expire la session Stripe ouverte, quelle que soit la passerelle active
            // (la commande peut avoir été démarrée avec Stripe avant un changement de configuration).
            $this->gateways->for(PaymentProvider::Stripe)->abandon($order);
        }

        $this->auditLogger->log('order.transition', 'Order', $order->getId()->toRfc4122(), [
            'transition' => $transition,
            'from' => $from?->value,
            'to' => $order->getStatus()->value,
        ] + (null !== $refundReference ? ['refund_reference' => $refundReference] : []));

        return self::TRANSITIONS[$transition];
    }

    /** Enregistre un remboursement non terminé sans appliquer la transition ; réconcilié par `StripeRefundReconciler`. */
    private function recordRefundInProgress(Order $order, PaymentRefund $refund): string
    {
        $recorded = $this->entityManager->wrapInTransaction(function () use ($order, $refund): bool {
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            if (!$this->orderProcessStateMachine->can($order, 'refund')) {
                return false;
            }
            $order->recordRefund($refund->reference, $refund->status);

            return true;
        });

        if (!$recorded) {
            $this->logRefundNotRecorded($order, $refund->reference, 'transition_blocked');

            throw new OrderTransitionException(self::REFUNDED_NOT_RECORDED_MESSAGE);
        }

        $context = ['order' => $order->getId()->toRfc4122(), 'refund_reference' => $refund->reference, 'refund_status' => $refund->status->value];
        if (RefundStatus::RequiresAction === $refund->status) {
            $this->logger->warning('Remboursement en attente d\'une action (requires_action) : à suivre dans le tableau de bord du prestataire.', $context);
        }
        $this->auditLogger->log('order.refund_requested', 'Order', $order->getId()->toRfc4122(), $context);

        return sprintf(self::REFUND_IN_PROGRESS_MESSAGE, $refund->status->value);
    }

    public function can(Order $order, string $transition): bool
    {
        return isset(self::TRANSITIONS[$transition]) && $this->orderProcessStateMachine->can($order, $transition);
    }

    private function logRefundNotRecorded(Order $order, ?string $refundReference, string $cause): void
    {
        if (null === $refundReference) {
            return;
        }

        $this->logger->critical('Remboursement effectué chez le prestataire mais non enregistré sur la commande : relancer le remboursement depuis le back-office.', [
            'order' => $order->getId()->toRfc4122(),
            'refund_reference' => $refundReference,
            'cause' => $cause,
        ]);
    }
}
