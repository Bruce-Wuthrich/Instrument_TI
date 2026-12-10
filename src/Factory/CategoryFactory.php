<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * Fabrique de catégories (racine par défaut ; passer `parent` pour une sous-catégorie).
 *
 * @extends PersistentObjectFactory<Category>
 */
final class CategoryFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Category::class;
    }

    protected function defaults(): array|callable
    {
        $name = ucfirst(self::faker()->unique()->words(2, true));

        return [
            'name' => $name,
            'slug' => (new AsciiSlugger())->slug($name)->lower()->toString(),
            'parent' => null,
            'description' => null,
            'position' => 0,
            'translations' => [],
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $attributes): Category {
            $category = new Category($attributes['name'], $attributes['slug'], $attributes['parent']);
            $category->setDescription($attributes['description']);
            $category->setPosition($attributes['position']);

            // `translations` : `locale => ['name' => …, 'slug' => …, 'description' => … (optionnel)]`.
            foreach ($attributes['translations'] as $locale => $t) {
                $category->addTranslation(new CategoryTranslation($category, $locale, $t['name'], $t['slug'], $t['description'] ?? null));
            }

            return $category;
        });
    }
}
