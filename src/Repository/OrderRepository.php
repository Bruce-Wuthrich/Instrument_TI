<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /**
     * Commandes d'un client, de la plus récente à la plus ancienne (lignes chargées d'un coup).
     *
     * @return list<Order>
     */
    public function findForCustomer(User $customer): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('i')
            ->leftJoin('o.items', 'i')
            ->andWhere('o.customer = :customer')
            ->setParameter('customer', $customer->getId(), UuidType::NAME)
            ->orderBy('o.createdAt', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Identifiants des commandes `pending_payment` créées à `$cutoff` ou avant (les plus anciennes d'abord).
     * Sélection légère (identifiants seulement) : l'appelant verrouille puis revérifie chaque commande.
     *
     * @return list<Uuid>
     */
    public function findExpiredPendingPaymentIds(\DateTimeImmutable $cutoff, int $limit): array
    {
        $rows = $this->createQueryBuilder('o')
            ->select('o.id')
            ->andWhere('o.status = :status')
            ->andWhere('o.createdAt <= :cutoff')
            ->setParameter('status', OrderStatus::PendingPayment)
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->orderBy('o.createdAt', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): Uuid => $row['id'] instanceof Uuid ? $row['id'] : Uuid::fromString((string) $row['id']), $rows);
    }
}
