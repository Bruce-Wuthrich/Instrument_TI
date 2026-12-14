<?php

declare(strict_types=1);

namespace App\Dto\Account;

use App\Validator\CurrentPassword;
use App\Validator\NotCurrentPassword;
use App\Validator\StrongPassword;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire « Changer mon mot de passe ». Les mots de passe en clair ne vivent que dans cet objet éphémère.
 *
 * Séquence de groupes : le groupe par défaut (mot de passe actuel, robustesse) d'abord, puis `NotCurrent`.
 * Un mot de passe actuel faux n'expose donc jamais si le nouveau est identique à l'actuel (pas de double oracle).
 */
#[Assert\GroupSequence(['PasswordChangeData', 'NotCurrent'])]
final class PasswordChangeData
{
    #[Assert\Sequentially([
        new Assert\NotBlank(message: 'validation.current_password_blank'),
        new CurrentPassword(),
    ])]
    public ?string $currentPassword = null;

    #[StrongPassword]
    // Évaluée seulement si le groupe précédent est valide : jamais de verdict sur le mot de passe actuel sans l'avoir prouvé.
    #[NotCurrentPassword(groups: ['NotCurrent'])]
    public ?string $newPassword = null;
}
