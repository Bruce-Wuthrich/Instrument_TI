<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\ProductImage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Vich\UploaderBundle\FileAbstraction\ReplacingFile;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique d'images de produit. `source` est un nom de fichier de `fixtures/images/` ;
 * il est passé à Vich via `ReplacingFile` (copie : le fichier source est conservé), et Vich
 * choisit le nom définitif et renseigne `imageFilename` à la persistance.
 *
 * @extends PersistentObjectFactory<ProductImage>
 */
final class ProductImageFactory extends PersistentObjectFactory
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    public static function class(): string
    {
        return ProductImage::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'product' => lazy(static fn () => ProductFactory::new()),
            'position' => 0,
            'altText' => 'Vue de l\'instrument',
            'source' => 'violons-1.jpg',
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $a): ProductImage {
            $image = new ProductImage($a['product'], $a['position'], $a['altText']);
            $image->setImageFile(new ReplacingFile($this->projectDir.'/fixtures/images/'.$a['source']));

            return $image;
        });
    }
}
