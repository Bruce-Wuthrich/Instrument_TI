<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Product;
use App\Entity\ProductTranslation;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique de produits. Prix en centimes (`int`). Par défaut, la catégorie est une feuille
 * (sous-catégorie d'une racine créée à la volée). `imagesCount` ajoute des images de démo
 * (copiées par Vich depuis `fixtures/images/`).
 *
 * @extends PersistentObjectFactory<Product>
 */
final class ProductFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Product::class;
    }

    /** Pièce de collection rare avec certificat d'authenticité. */
    public function rare(): static
    {
        return $this->with([
            'isRare' => true,
            'hasCertificate' => true,
            'makerName' => 'Giovanni Battista Ferrante',
            'yearMade' => 1742,
            'provenance' => 'Crémone, Italie',
            'priceInCents' => 4_850_000,
            'stock' => 1,
        ]);
    }

    public function withImages(int $count): static
    {
        return $this->with(['imagesCount' => $count]);
    }

    protected function defaults(): array|callable
    {
        return [
            'name' => 'Violon d\'étude '.self::faker()->unique()->numerify('Modèle ###'),
            'description' => self::faker()->paragraph(),
            'priceInCents' => self::faker()->numberBetween(180, 650) * 100,
            'stock' => self::faker()->numberBetween(0, 12),
            'category' => lazy(static fn () => CategoryFactory::new([
                'parent' => CategoryFactory::new(),
            ])),
            'isPublished' => true,
            'makerName' => null,
            'yearMade' => null,
            'provenance' => null,
            'hasCertificate' => false,
            'isRare' => false,
            'translations' => [],
            'imagesCount' => 0,
            'imageSlug' => 'violons',
        ];
    }

    protected function initialize(): static
    {
        return $this
            ->instantiateWith(function (array $a): Product {
                $product = new Product($a['name'], $a['description'], $a['priceInCents'], $a['category'], $a['stock']);
                $product->setIsPublished($a['isPublished'])
                    ->setMakerName($a['makerName'])
                    ->setYearMade($a['yearMade'])
                    ->setProvenance($a['provenance'])
                    ->setHasCertificate($a['hasCertificate'])
                    ->setIsRare($a['isRare']);

                // `translations` : `locale => ['name' => …, 'description' => …, 'provenance' => … (optionnel)]`.
                foreach ($a['translations'] as $locale => $t) {
                    $product->addTranslation(new ProductTranslation($product, $locale, $t['name'], $t['description'], $t['provenance'] ?? null));
                }

                for ($i = 1; $i <= $a['imagesCount']; ++$i) {
                    $product->addImage(
                        ProductImageFactory::new([
                            'product' => $product,
                            'position' => $i - 1,
                            'source' => sprintf('%s-%d.jpg', $a['imageSlug'], (($i - 1) % 3) + 1),
                            'altText' => sprintf('%s, vue %d', $a['name'], $i),
                        ])->withoutPersisting()->create(),
                    );
                }

                return $product;
            })
        ;
    }
}
