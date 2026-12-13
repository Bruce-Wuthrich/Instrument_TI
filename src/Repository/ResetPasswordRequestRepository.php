<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Persistence\Repository\ResetPasswordRequestRepositoryTrait;
use SymfonyCasts\Bundle\ResetPassword\Persistence\ResetPasswordRequestRepositoryInterface;

/**
 * @extends ServiceEntityRepository<ResetPasswordRequest>
 */
class ResetPasswordRequestRepository extends ServiceEntityRepository implements ResetPasswordRequestRepositoryInterface
{
    use ResetPasswordRequestRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ResetPasswordRequest::class);
    }

    /**
     * Supprime la seule demande portant ce sélecteur. À préférer à `removeResetPasswordRequest()` du bundle,
     * qui supprime toutes les demandes du compte (requête `WHERE user = :user`).
     */
    public function removeBySelector(string $selector): void
    {
        $this->createQueryBuilder('t')
            ->delete()
            ->where('t.selector = :selector')
            ->setParameter('selector', $selector)
            ->getQuery()
            ->execute();
    }

    /**
     * Consomme la demande portant ce sélecteur, pour ce compte, si elle n'est pas expirée : `DELETE` conditionnel,
     * à appeler dans la transaction qui change le mot de passe. Le verrou de ligne pris par le `DELETE` (InnoDB)
     * fait attendre une soumission concurrente du même jeton jusqu'au commit, après quoi elle ne supprime rien.
     *
     * @return bool vrai si cet appel a consommé la demande (une seule soumission gagne)
     */
    public function claim(string $selector, User $user, \DateTimeImmutable $now): bool
    {
        $supprimees = $this->createQueryBuilder('t')
            ->delete()
            ->where('t.selector = :selector')
            ->andWhere('t.user = :user')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('selector', $selector)
            ->setParameter('user', $user->getId(), UuidType::NAME)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();

        return 1 === $supprimees;
    }

    public function createResetPasswordRequest(object $user, \DateTimeInterface $expiresAt, string $selector, string $hashedToken): ResetPasswordRequestInterface
    {
        return new ResetPasswordRequest($user, $expiresAt, $selector, $hashedToken);
    }
}
