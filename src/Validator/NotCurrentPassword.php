<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** Le nouveau mot de passe doit différer de celui de l'utilisateur connecté. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class NotCurrentPassword extends Constraint
{
    public string $message = 'validation.password_same_as_current';
}
