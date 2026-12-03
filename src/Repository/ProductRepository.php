<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\CatalogueQuery;
use App\Dto\ProductPage;
use App\Entity\Category;
use App\Entity\Product;
use App\Enum\ProductSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public const PER_PAGE = 12;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /** Produit publié (ou null) : utilisé par `#[MapEntity(expr: ...)]` pour renvoyer un 404. */
    public function findOnePublished(string $id): ?Product
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->publishedQuery()
            ->andWhere('p.id = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Page de produits publiés, filtrés et triés. Pour une catégorie racine, inclut ses sous-catégories.
     */
    public function findPage(?Category $category, CatalogueQuery $query): ProductPage
    {
        $qb = $this->publishedQuery();

        if (null !== $category) {
            $qb->andWhere('p.category = :category OR cat.parent = :category')
                ->setParameter('category', $category->getId(), 'uuid');
        }
        if ($query->rare) {
            $qb->andWhere('p.isRare = true');
        }

        match ($query->sort) {
            ProductSort::PriceAsc => $qb->orderBy('p.priceInCents', 'ASC'),
            ProductSort::PriceDesc => $qb->orderBy('p.priceInCents', 'DESC'),
            ProductSort::Newest => $qb->orderBy('p.createdAt', 'DESC'),
        };
        $qb->addOrderBy('p.id', 'DESC') // ordre stable (UUIDv7 chronologique)
            ->setFirstResult(($query->page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE);

        $paginator = new Paginator($qb->getQuery(), true);

        return new ProductPage(
            array_values(iterator_to_array($paginator, false)),
            count($paginator),
            $query->page,
            self::PER_PAGE,
        );
    }

    /**
     * Derniers produits publiés (accueil).
     *
     * @return list<Product>
     */
    public function findLatest(int $limit, bool $rareOnly = false): array
    {
        $qb = $this->publishedQuery()
            ->orderBy('p.createdAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit);
        if ($rareOnly) {
            $qb->andWhere('p.isRare = true');
        }

        return $qb->getQuery()->getResult();
    }

    private function publishedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->addSelect('cat', 'img')
            ->join('p.category', 'cat')
            ->leftJoin('p.images', 'img')
            ->where('p.isPublished = true');
    }
}
