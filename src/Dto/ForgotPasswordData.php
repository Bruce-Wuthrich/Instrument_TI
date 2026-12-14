<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire « mot de passe oublié ». Aucune contrainte d'existence : la validation ne doit pas révéler si un compte existe.
 */
final class ForgotPasswordData
{
    #[Assert\NotBlank(message: 'validation.email_required')]
    #[Assert\Email(message: 'validation.email_invalid')]
    #[Assert\Length(max: 180, maxMessage: 'validation.email_too_long')]
    public string $email = '';
}
