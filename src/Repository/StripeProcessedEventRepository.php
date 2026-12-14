<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StripeProcessedEvent;
use App\Enum\StripeEventOutcome;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StripeProcessedEvent>
 */
class StripeProcessedEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StripeProcessedEvent::class);
    }

    public function findOneByEventId(string $eventId): ?StripeProcessedEvent
    {
        return $this->findOneBy(['eventId' => $eventId]);
    }

    /**
     * Événements dont le remboursement automatique est toujours en attente depuis avant `$before`.
     *
     * @return list<StripeProcessedEvent>
     */
    public function findPendingRefundsBefore(\DateTimeImmutable $before, int $limit): array
    {
        /** @var list<StripeProcessedEvent> $events */
        $events = $this->createQueryBuilder('e')
            ->andWhere('e.outcome = :outcome')
            ->andWhere('e.updatedAt < :before')
            ->setParameter('outcome', StripeEventOutcome::RefundPending)
            ->setParameter('before', $before)
            ->orderBy('e.updatedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $events;
    }

    /**
     * Remboursements automatiques créés chez Stripe mais pas terminés (`pending` / `requires_action`), à réconcilier.
     *
     * @return list<StripeProcessedEvent>
     */
    public function findProcessingRefunds(int $limit): array
    {
        /** @var list<StripeProcessedEvent> $events */
        $events = $this->createQueryBuilder('e')
            ->andWhere('e.outcome = :outcome')
            ->andWhere('e.refundId IS NOT NULL')
            ->setParameter('outcome', StripeEventOutcome::RefundProcessing)
            ->orderBy('e.updatedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $events;
    }

    /**
     * Réserve un événement pour une reprise : met `updatedAt` à `$now` seulement s'il est encore `refund_pending` et
     * plus ancien que `$before` (mise à jour conditionnelle atomique : deux reprises ne prennent jamais le même événement).
     */
    public function claimPendingRefund(StripeProcessedEvent $event, \DateTimeImmutable $before, \DateTimeImmutable $now): bool
    {
        $affected = $this->getEntityManager()->createQueryBuilder()
            ->update(StripeProcessedEvent::class, 'e')
            ->set('e.updatedAt', ':now')
            ->where('e.id = :id')
            ->andWhere('e.outcome = :outcome')
            ->andWhere('e.updatedAt < :before')
            ->setParameter('now', $now)
            ->setParameter('id', $event->getId(), 'uuid')
            ->setParameter('outcome', StripeEventOutcome::RefundPending)
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();

        return 1 === $affected;
    }
}
