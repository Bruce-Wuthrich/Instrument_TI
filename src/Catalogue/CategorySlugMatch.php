<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Entity\Category;

/** Résultat de la résolution d'un slug : la catégorie et si l'URL demandée est son URL canonique dans la langue. */
final readonly class CategorySlugMatch
{
    public function __construct(
        public Category $category,
        public bool $canonical,
    ) {
    }
}
