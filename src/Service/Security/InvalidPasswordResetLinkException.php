<?php

declare(strict_types=1);

namespace App\Service\Security;

/**
 * Lien de réinitialisation invalide, expiré ou déjà utilisé : une seule exception, quelle que soit la cause (ADR 0008, §2).
 */
final class InvalidPasswordResetLinkException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Lien de réinitialisation invalide ou expiré.', 0, $previous);
    }
}
