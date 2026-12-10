<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Contrainte de classe pour Category (ADR 0006 § 6) : un slug traduit ne doit pas être le slug français
 * d'une autre catégorie, ni le slug traduit d'une autre catégorie dans la même langue ; le slug français ne doit
 * pas être le slug traduit d'une autre catégorie (quelle que soit la langue). Sans cela, une catégorie pourrait
 * devenir inaccessible. Un slug traduit égal au slug français de la même catégorie est permis.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class UniqueLocalizedSlug extends Constraint
{
    public string $translatedTakenByFrenchMessage = 'validation.admin.translated_slug_taken_by_french';
    public string $translatedTakenMessage = 'validation.admin.translated_slug_taken';
    public string $frenchTakenByTranslationMessage = 'validation.admin.french_slug_taken_by_translation';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
