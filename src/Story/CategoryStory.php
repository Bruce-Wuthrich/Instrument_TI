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
     * Descriptions françaises (langue de référence) ; les traductions en, es et nl de
     * `data/catalogue_translations.php` en disent la même chose.
     *
     * @var array<string, string>
     */
    public const DESCRIPTIONS = [
        'violon' => 'Violons, archets, cordes, étuis et accessoires pour le violoniste.',
        'violons' => 'De l\'instrument d\'étude au violon ancien de l\'école crémonaise.',
        'archets-violon' => 'Archets en fibre de carbone et en pernambouc, jusqu\'aux pièces d\'époque.',
        'cordes-violon' => 'Cordes en boyau, synthétiques et en acier, dans toutes les tensions.',
        'etuis-violon' => 'Étuis rigides, étuis contour et housses souples pour protéger votre violon.',
        'accessoires-violon' => 'Mentonnières, cale-épaules, sourdines et chevalets.',
        'violoncelle' => 'Violoncelles, archets, cordes, housses et accessoires pour le violoncelliste.',
        'violoncelles' => 'Du violoncelle d\'étude à l\'instrument ancien de l\'école vénitienne.',
        'archets-violoncelle' => 'Archets en fibre de carbone et en pernambouc, jusqu\'aux archets de soliste.',
        'cordes-violoncelle' => 'Cordes en métal filé, synthétiques et en boyau.',
        'etuis-violoncelle' => 'Housses rembourrées et étuis rigides pour transporter votre violoncelle.',
        'accessoires-violoncelle' => 'Piques, supports de pique, chevalets et sourdines.',
        'entretien-divers' => 'Colophane, produits d\'entretien, accordeurs et métronomes.',
        'colophanes' => 'Colophanes claires et sombres pour violon et violoncelle.',
        'entretien-nettoyage' => 'Tout ce qu\'il faut pour conserver en bon état le vernis, le bois et les cordes.',
        'accordeurs-metronomes' => 'Accordeurs à pince et métronomes mécaniques ou numériques.',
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
        // Traductions de démo (en, es, nl) : voir `data/catalogue_translations.php` (ADR 0006 § 9).
        /** @var array{categories: array<string, array<string, array{name: string, slug: string, description: string}>>} $data */
        $data = require __DIR__.'/data/catalogue_translations.php';
        $translations = $data['categories'];

        $rootPosition = 0;
        foreach (self::TREE as $rootSlug => $root) {
            $parent = CategoryFactory::createOne([
                'name' => $root['name'],
                'slug' => $rootSlug,
                'description' => self::DESCRIPTIONS[$rootSlug],
                'position' => $rootPosition++,
                'translations' => $translations[$rootSlug] ?? [],
            ]);
            $this->addState($rootSlug, $parent);

            $position = 0;
            foreach ($root['children'] as $slug => $name) {
                $this->addState($slug, CategoryFactory::createOne([
                    'name' => $name,
                    'slug' => $slug,
                    'description' => self::DESCRIPTIONS[$slug],
                    'parent' => $parent,
                    'position' => $position++,
                    'translations' => $translations[$slug] ?? [],
                ]));
            }
        }
    }
}
