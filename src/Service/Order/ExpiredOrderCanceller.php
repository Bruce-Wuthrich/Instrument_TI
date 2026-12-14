<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use App\Repository\OrderRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Annule les commandes `pending_payment` dont le délai de paiement est dépassé (ADR 0007).
 *
 * Une transaction par commande : verrou `PESSIMISTIC_WRITE`, revérification (statut et délai), puis transition
 * `cancel` du workflow. L'email part après le commit de sa commande. Idempotent : un second passage, ou deux
 * exécutions simultanées, n'annulent rien de plus et n'envoient aucun second email.
 * Aucune donnée personnelle dans les journaux (UUID seulement).
 */
final class ExpiredOrderCanceller
{
    public const DEFAULT_LIMIT = 200;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly OrderPaymentDeadline $deadline,
        private readonly OrderCancellationMailer $mailer,
        private readonly PaymentGatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Commandes candidates (sans verrou ni effet), pour `--dry-run`.
     *
     * @return list<array{id: Uuid, createdAt: \DateTimeImmutable}>
     */
    public function candidates(int $limit = self::DEFAULT_LIMIT): array
    {
        $candidates = [];
        foreach ($this->orders->findExpiredPendingPaymentIds($this->deadline->cutoff(), $limit) as $id) {
            $order = $this->orders->find($id);
            if ($order instanceof Order) {
                $candidates[] = ['id' => $id, 'createdAt' => $order->getCreatedAt()];
            }
        }
        $this->entityManager->clear();

        return $candidates;
    }

    public function cancelExpired(int $limit = self::DEFAULT_LIMIT): ExpiredOrdersReport
    {
        $startedAt = hrtime(true);
        $ids = $this->orders->findExpiredPendingPaymentIds($this->deadline->cutoff(), $limit);
        $limitReached = \count($ids) >= $limit;
        if ($limitReached) {
            $this->logger->warning('Annulation des commandes expirées : limite du lot atteinte, le reste sera traité au prochain passage.', ['limit' => $limit]);
        }

        $cancelled = [];
        $skipped = 0;
        $error = null;

        foreach ($ids as $id) {
            try {
                $order = $this->cancelOne($id);
            } catch (\Throwable $e) {
                // Verrou expiré, base indisponible… : le lot s'arrête, la commande sera reprise au passage suivant.
                $error = $e::class.' : '.$e->getMessage();
                $this->logger->error('Annulation d\'une commande expirée impossible : lot interrompu.', ['order' => $id->toRfc4122(), 'exception' => $e]);
                break;
            }

            if (null === $order) {
                ++$skipped;
                $this->entityManager->clear();
                continue;
            }

            $cancelled[] = $id;
            $this->logger->info('Commande annulée : délai de paiement dépassé.', [
                'order' => $id->toRfc4122(),
                'createdAt' => $order->getCreatedAt()->format(\DATE_ATOM),
                'expiresAt' => $this->deadline->expiresAt($order)->format(\DATE_ATOM),
            ]);

            // Après le commit, au mieux : expire la session Stripe ouverte (jamais bloquant, jamais payable après l'annulation).
            if (null !== $order->getStripeCheckoutSessionId()) {
                try {
                    $this->gateways->for(PaymentProvider::Stripe)->abandon($order);
                } catch (\Throwable $e) {
                    $this->logger->warning('Expiration de la session Stripe impossible après l\'annulation.', ['order' => $id->toRfc4122(), 'class' => $e::class]);
                }
            }

            // Après le commit : une erreur d'envoi n'annule pas l'annulation.
            try {
                $this->mailer->sendExpired($order);
            } catch (\Throwable $e) {
                $this->logger->error('Échec de l\'envoi de l\'email d\'annulation de commande.', ['order' => $id->toRfc4122(), 'exception' => $e]);
            }
            $this->entityManager->clear();
        }

        $this->logger->info('Annulation des commandes expirées terminée.', [
            'cancelled' => \count($cancelled),
            'skipped' => $skipped,
            'durationMs' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
        ]);

        return new ExpiredOrdersReport($cancelled, $skipped, $limitReached, $error);
    }

    /** @return Order|null la commande annulée, ou null si elle a été ignorée après revérification */
    private function cancelOne(Uuid $id): ?Order
    {
        return $this->entityManager->wrapInTransaction(function () use ($id): ?Order {
            $order = $this->entityManager->find(Order::class, $id, LockMode::PESSIMISTIC_WRITE);

            // Revérification sous verrou : payée, annulée ou supprimée entre-temps, ou délai non passé.
            if (!$order instanceof Order
                || OrderStatus::PendingPayment !== $order->getStatus()
                || !$this->deadline->isPassed($order)) {
                return null;
            }

            $this->orderProcessStateMachine->apply($order, 'cancel', ['reason' => 'payment_expired']);

            return $order;
        });
    }
}
