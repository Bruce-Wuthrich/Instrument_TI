<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Le produit doit être rattaché à une catégorie « feuille » (sans sous-catégories).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class LeafCategory extends Constraint
{
    public string $message = 'La catégorie « {{ category }} » contient des sous-catégories : choisissez une sous-catégorie.';
}
