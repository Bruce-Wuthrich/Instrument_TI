<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Met à jour automatiquement le hachage du mot de passe au fil du temps.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances de "%s" attendues, "%s" reçu.', User::class, $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }

    /**
     * Nombre d'administrateurs autres que `$user`, après verrouillage (SELECT ... FOR UPDATE) de TOUS les
     * administrateurs : deux rétrogradations simultanées se sérialisent au lieu de se croiser.
     * À appeler dans une transaction.
     */
    public function countOtherAdminsLocked(User $user): int
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->getEntityManager()
            ->createQuery('SELECT u.id FROM '.User::class.' u WHERE u.roles LIKE :role')
            ->setParameter('role', '%"ROLE_ADMIN"%', 'string')
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        return \count(array_filter($rows, static fn (array $row): bool => !$row['id']->equals($user->getId())));
    }
}
