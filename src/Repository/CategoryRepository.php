<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Category;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Category>
 */
class CategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Category::class);
    }

    /**
     * Catégories racines, triées par position (menu).
     *
     * @return list<Category>
     */
    public function findRoots(): array
    {
        return $this->findBy(['parent' => null], ['position' => 'ASC']);
    }

    /**
     * Racines avec leurs sous-catégories (menu), en une seule requête.
     *
     * @return list<Category>
     */
    public function findRootsWithChildren(): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('child', 'tr', 'childTr')
            ->leftJoin('c.children', 'child')
            ->leftJoin('c.translations', 'tr')
            ->leftJoin('child.translations', 'childTr')
            ->where('c.parent IS NULL')
            ->orderBy('c.position', 'ASC')
            ->addOrderBy('child.position', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
