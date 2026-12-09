<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\User;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire d'inscription. Le mot de passe en clair ne vit que dans cet objet
 * éphémère : il n'est jamais persisté (seul le hash est stocké sur `User`).
 */
#[UniqueEntity(fields: ['email'], entityClass: User::class, message: 'validation.email_taken')]
final class RegistrationData
{
    #[Assert\NotBlank(message: 'validation.email_required')]
    #[Assert\Email(message: 'validation.email_invalid')]
    #[Assert\Length(max: 180, maxMessage: 'validation.email_too_long')]
    public string $email = '';

    #[Assert\NotBlank(message: 'validation.first_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.first_name_too_long')]
    public string $firstName = '';

    #[Assert\NotBlank(message: 'validation.last_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.last_name_too_long')]
    public string $lastName = '';

    #[Assert\NotBlank(message: 'validation.password_required')]
    #[Assert\Length(min: 10, max: 4096, minMessage: 'validation.password_too_short')]
    #[Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'validation.password_weak')]
    #[Assert\NotCompromisedPassword(message: 'validation.password_compromised', skipOnError: true)]
    public string $plainPassword = '';
}
