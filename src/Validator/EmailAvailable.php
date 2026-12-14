<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Aucun AUTRE compte n'utilise cet email (l'adresse actuelle de l'utilisateur connecté est acceptée).
 * Le filet de sécurité reste la contrainte d'unicité de la base (`EmailAlreadyUsedException`).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class EmailAvailable extends Constraint
{
    public string $message = 'validation.email_taken';
}
