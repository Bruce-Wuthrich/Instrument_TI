<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\CatalogueQuery;
use App\Dto\ProductPage;
use App\Entity\Category;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Enum\ProductSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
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

    /** Vrai si au moins une ligne de commande référence ce produit (il ne doit alors plus être supprimé). */
    public function isSold(Product $product): bool
    {
        return (int) $this->getEntityManager()->createQuery(
            'SELECT COUNT(i.id) FROM '.OrderItem::class.' i WHERE i.product = :product',
        )->setParameter('product', $product->getId(), 'uuid')->getSingleScalarResult() > 0;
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
     * Produits publiés correspondant aux UUID donnés (une seule requête, images incluses).
     *
     * @param list<string> $ids UUID au format RFC 4122
     *
     * @return array<string, Product> indexés par UUID RFC 4122 ; les produits absents ou non publiés manquent
     */
    public function findPublishedByIds(array $ids): array
    {
        $uuids = [];
        foreach ($ids as $id) {
            if (Uuid::isValid($id)) {
                $uuids[] = Uuid::fromString($id)->toBinary(); // colonne BINARY(16)
            }
        }
        if ([] === $uuids) {
            return [];
        }

        /** @var list<Product> $products */
        $products = $this->publishedQuery()
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', $uuids, ArrayParameterType::BINARY)
            ->getQuery()
            ->getResult();

        $indexed = [];
        foreach ($products as $product) {
            $indexed[$product->getId()->toRfc4122()] = $product;
        }

        return $indexed;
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

        // Paginator : la limite porte sur les produits, pas sur les lignes SQL issues des jointures de collections.
        return array_values(iterator_to_array(new Paginator($qb->getQuery(), true), false));
    }

    private function publishedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            // Traductions chargées par jointure : sans cela, `fetch: 'EAGER'` déclenche une requête par produit
            // et par catégorie (N+1, ADR 0006 § 5).
            ->addSelect('cat', 'img', 'tr', 'catTr')
            ->join('p.category', 'cat')
            ->leftJoin('p.images', 'img')
            ->leftJoin('p.translations', 'tr')
            ->leftJoin('cat.translations', 'catTr')
            ->where('p.isPublished = true');
    }
}
