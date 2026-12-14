<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Le mot de passe saisi est celui de l'utilisateur connecté. Chaque échec est compté par `PasswordAttemptGuard`
 * (limite quotidienne contre les essais en rafale depuis une session volée).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class CurrentPassword extends Constraint
{
    public string $message = 'validation.current_password_invalid';
}
