<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * Règles de robustesse du mot de passe, source unique de l'inscription et de la réinitialisation (ADR 0008, §7).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class StrongPassword extends Compound
{
    /**
     * @param array<string, mixed> $options
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\NotBlank(message: 'validation.password_required'),
            new Assert\Length(min: 10, max: 4096, minMessage: 'validation.password_too_short'),
            new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'validation.password_weak'),
            new Assert\NotCompromisedPassword(message: 'validation.password_compromised', skipOnError: true),
        ];
    }
}
