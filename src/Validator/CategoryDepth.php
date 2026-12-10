<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Contrainte de classe pour Category : arbre à 2 niveaux, pas d'auto-parenté,
 * pas de produits dans une catégorie qui a des enfants.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class CategoryDepth extends Constraint
{
    public string $selfParentMessage = 'validation.admin.category_self_parent';
    public string $depthMessage = 'validation.admin.category_depth';
    public string $productsAndChildrenMessage = 'validation.admin.category_products_and_children';
    public string $hasChildrenMessage = 'validation.admin.category_cannot_become_child';
    public string $parentHasProductsMessage = 'validation.admin.category_parent_has_products';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
