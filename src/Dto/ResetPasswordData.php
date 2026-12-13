<?php

declare(strict_types=1);

namespace App\Dto;

use App\Validator\StrongPassword;

/**
 * Nouveau mot de passe saisi lors de la réinitialisation. Le mot de passe en clair ne vit que dans cet objet éphémère.
 */
final class ResetPasswordData
{
    #[StrongPassword]
    public ?string $plainPassword = null;
}
