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
    public string $selfParentMessage = 'Une catégorie ne peut pas être son propre parent.';
    public string $depthMessage = 'La profondeur maximale des catégories est de 2 niveaux : le parent choisi est déjà une sous-catégorie.';
    public string $productsAndChildrenMessage = 'Une catégorie qui contient des sous-catégories ne peut pas contenir de produits.';
    public string $hasChildrenMessage = 'Cette catégorie contient des sous-catégories : elle ne peut pas devenir elle-même une sous-catégorie (2 niveaux maximum).';
    public string $parentHasProductsMessage = 'Le parent choisi contient déjà des produits : il ne peut pas recevoir de sous-catégories.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
