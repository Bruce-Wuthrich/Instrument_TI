<?php

declare(strict_types=1);

namespace App\Dto\Account;

use App\Entity\User;
use App\Validator\CurrentPassword;
use App\Validator\EmailAvailable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire « Modifier mon profil ». Jamais lié à l'entité `User` (objet du jeton de session) :
 * l'entité n'est modifiée que par `ProfileUpdater`, après validation.
 *
 * Le mot de passe actuel n'est exigé que si l'email change : le groupe `email_change` est ajouté
 * par le formulaire dans ce cas seulement.
 */
final class ProfileData
{
    public const string GROUP_EMAIL_CHANGE = 'email_change';

    #[Assert\NotBlank(message: 'validation.first_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.first_name_too_long')]
    public string $firstName = '';

    #[Assert\NotBlank(message: 'validation.last_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.last_name_too_long')]
    public string $lastName = '';

    #[Assert\NotBlank(message: 'validation.email_required')]
    #[Assert\Email(message: 'validation.email_invalid')]
    #[Assert\Length(max: 180, maxMessage: 'validation.email_too_long')]
    #[EmailAvailable]
    public string $email = '';

    #[Assert\Sequentially([
        new Assert\NotBlank(message: 'validation.current_password_required'),
        new CurrentPassword(),
    ], groups: [self::GROUP_EMAIL_CHANGE])]
    public ?string $currentPassword = null;

    public static function fromUser(User $user): self
    {
        $data = new self();
        $data->firstName = $user->getFirstName();
        $data->lastName = $user->getLastName();
        $data->email = $user->getEmail();

        return $data;
    }
}
