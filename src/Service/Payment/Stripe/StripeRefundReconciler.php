<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\PaymentProvider;
use App\Payment\RefundStatus;
use App\Payment\Stripe\StripeApi;
use App\Repository\StripeProcessedEventRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Réconciliation planifiée des remboursements Stripe non terminés (STRIPE-REFUND-STATUS-001). À chaque passage,
 * TOUS les remboursements de l'intention de paiement sont relus et agrégés HORS transaction : seul un total
 * `succeeded` couvrant le montant encaissé finalise. L'état est ensuite appliqué sous verrou après revérification.
 *
 * - remboursements automatiques (`refund_processing`) : `refunded` + email, ou `refund_failed` (intervention) ;
 * - remboursements du back-office (commande payée ou expédiée, `refund_status` en cours) : transition `refund` au
 *   succès ; sur `failed` / `canceled`, la commande reste payée, statut d'échec enregistré, journal critique
 *   (l'administrateur peut relancer le remboursement).
 */
class StripeRefundReconciler
{
    public const int DEFAULT_LIMIT = 50;

    public function __construct(
        private readonly StripeProcessedEventRepository $events,
        private readonly StripeAutomaticRefunder $refunder,
        private readonly StripeApi $stripe,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{succeeded: int, failed: int, in_progress: int, errors: int}
     */
    public function reconcile(int $limit = self::DEFAULT_LIMIT): array
    {
        $report = ['succeeded' => 0, 'failed' => 0, 'in_progress' => 0, 'errors' => 0];

        foreach ($this->events->findProcessingRefunds($limit) as $event) {
            try {
                $this->count($report, $this->refunder->reconcile($event));
            } catch (\Throwable $e) {
                // Panne ou configuration : l'événement reste `refund_processing`, repris au passage suivant.
                $this->logger->warning('Réconciliation d\'un remboursement Stripe automatique impossible.', ['event' => $event->getEventId(), 'class' => $e::class]);
                ++$report['errors'];
            }
        }

        foreach ($this->findOrdersWithRefundInProgress($limit) as $order) {
            try {
                $this->count($report, $this->reconcileOrder($order));
            } catch (\Throwable $e) {
                $this->logger->warning('Réconciliation d\'un remboursement Stripe du back-office impossible.', ['order' => $order->getId()->toRfc4122(), 'class' => $e::class]);
                ++$report['errors'];
            }
        }

        return $report;
    }

    private function reconcileOrder(Order $order): RefundStatus
    {
        $reference = (string) $order->getRefundReference();
        // Hors transaction : état agrégé de TOUS les remboursements de l'intention de paiement (succès seulement si
        // les remboursements réussis couvrent le montant encaissé).
        $refund = $this->stripe->retrieveRefundState((string) $order->getPaymentReference());
        $context = ['order' => $order->getId()->toRfc4122(), 'refund_reference' => $reference, 'refund_status' => $refund->status->value];

        $this->entityManager->wrapInTransaction(function () use ($order, $reference, $refund, $context): void {
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            // Revérification sous verrou : un autre passage ou l'administrateur a pu agir entre-temps.
            if ($order->getRefundReference() !== $reference || true !== $order->getRefundStatus()?->isInProgress()) {
                return;
            }

            $order->recordRefund($reference, $refund->status);
            if (!$refund->status->isSucceeded()) {
                if ($refund->status->isFailure()) {
                    $this->logger->critical('Remboursement Stripe du back-office en échec : la commande reste payée, relancer ou traiter dans le tableau de bord Stripe.', $context);
                } elseif (RefundStatus::RequiresAction === $refund->status) {
                    $this->logger->warning('Remboursement Stripe du back-office en attente d\'une action (requires_action).', $context);
                }

                return;
            }

            if (!$this->orderProcessStateMachine->can($order, 'refund')) {
                $this->logger->critical('Remboursement Stripe confirmé mais transition `refund` impossible : traitement manuel.', $context + ['status' => $order->getStatus()->value]);

                return;
            }
            $this->orderProcessStateMachine->apply($order, 'refund');
            $this->logger->info('Remboursement Stripe du back-office confirmé : commande remboursée.', $context);
        });

        return $refund->status;
    }

    /** @return list<Order> */
    private function findOrdersWithRefundInProgress(int $limit): array
    {
        /** @var list<Order> $orders */
        $orders = $this->entityManager->createQueryBuilder()
            ->select('o')
            ->from(Order::class, 'o')
            ->andWhere('o.paymentProvider = :provider')
            ->andWhere('o.refundStatus IN (:inProgress)')
            ->andWhere('o.status IN (:refundable)')
            ->andWhere('o.refundReference IS NOT NULL')
            ->andWhere('o.paymentReference IS NOT NULL')
            ->setParameter('provider', PaymentProvider::Stripe)
            ->setParameter('inProgress', [RefundStatus::Pending->value, RefundStatus::RequiresAction->value])
            ->setParameter('refundable', [OrderStatus::Paid->value, OrderStatus::Shipped->value])
            ->orderBy('o.updatedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $orders;
    }

    /** @param array{succeeded: int, failed: int, in_progress: int, errors: int} $report */
    private function count(array &$report, RefundStatus $status): void
    {
        match (true) {
            $status->isSucceeded() => ++$report['succeeded'],
            $status->isFailure() => ++$report['failed'],
            default => ++$report['in_progress'],
        };
    }
}
