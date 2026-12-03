<?php

declare(strict_types=1);

namespace App\Story;

use App\Factory\CategoryFactory;
use Zenstruck\Foundry\Story;

/**
 * Arbre des catégories de la boutique (docs/architecture/database-schema.md §3.2, ADR 0001) :
 * 3 racines et 13 sous-catégories, soit 16 catégories. Chaque catégorie est mémorisée sous son slug
 * (`CategoryStory::get('violons')`).
 */
final class CategoryStory extends Story
{
    /** @var array<string, array{name: string, children: array<string, string>}> */
    public const TREE = [
        'violon' => ['name' => 'Violon', 'children' => [
            'violons' => 'Violons',
            'archets-violon' => 'Archets de violon',
            'cordes-violon' => 'Cordes de violon',
            'etuis-violon' => 'Étuis de violon',
            'accessoires-violon' => 'Accessoires pour violon',
        ]],
        'violoncelle' => ['name' => 'Violoncelle', 'children' => [
            'violoncelles' => 'Violoncelles',
            'archets-violoncelle' => 'Archets de violoncelle',
            'cordes-violoncelle' => 'Cordes de violoncelle',
            'etuis-violoncelle' => 'Housses et étuis de violoncelle',
            'accessoires-violoncelle' => 'Accessoires pour violoncelle',
        ]],
        'entretien-divers' => ['name' => 'Entretien et divers', 'children' => [
            'colophanes' => 'Colophanes',
            'entretien-nettoyage' => 'Entretien et nettoyage',
            'accordeurs-metronomes' => 'Accordeurs et métronomes',
        ]],
    ];

    /**
     * Slugs des sous-catégories (les seules à recevoir des produits).
     *
     * @return list<string>
     */
    public static function leafSlugs(): array
    {
        $slugs = [];
        foreach (self::TREE as $root) {
            array_push($slugs, ...array_keys($root['children']));
        }

        return $slugs;
    }

    public function build(): void
    {
        $rootPosition = 0;
        foreach (self::TREE as $rootSlug => $root) {
            $parent = CategoryFactory::createOne([
                'name' => $root['name'],
                'slug' => $rootSlug,
                'position' => $rootPosition++,
            ]);
            $this->addState($rootSlug, $parent);

            $position = 0;
            foreach ($root['children'] as $slug => $name) {
                $this->addState($slug, CategoryFactory::createOne([
                    'name' => $name,
                    'slug' => $slug,
                    'parent' => $parent,
                    'position' => $position++,
                ]));
            }
        }
    }
}
