<?php

declare(strict_types=1);

namespace App\Service\Security;

/**
 * Trop de demandes pour la même adresse (limiteur `password_reset_email`). S'applique aussi aux adresses inconnues.
 */
final class PasswordResetThrottledException extends \RuntimeException
{
    public function __construct(public readonly int $retryAfterInSeconds)
    {
        parent::__construct('Trop de demandes de réinitialisation pour cette adresse.');
    }
}
