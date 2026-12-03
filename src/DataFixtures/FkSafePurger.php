<?php

declare(strict_types=1);

namespace App\DataFixtures;

use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\Common\DataFixtures\Purger\ORMPurgerInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Purge de base par DELETE avec contrôle des clés étrangères suspendu le temps de la purge.
 *
 * Nécessaire parce que `category.parent_id` est une FK auto-référente en RESTRICT : le purger
 * par défaut ne peut pas supprimer l'arbre ligne par ligne, et TRUNCATE casse la transaction.
 * À n'utiliser qu'en dev / test.
 */
final class FkSafePurger implements ORMPurgerInterface
{
    private ORMPurger $inner;

    private EntityManagerInterface $em;

    /**
     * @param list<string> $excluded
     */
    public function __construct(EntityManagerInterface $em, private readonly array $excluded = [])
    {
        $this->setEntityManager($em);
    }

    public function setEntityManager(EntityManagerInterface $em): void
    {
        $this->em = $em;
        $this->inner = new ORMPurger($em, $this->excluded);
    }

    public function purge(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->inner->purge();
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
