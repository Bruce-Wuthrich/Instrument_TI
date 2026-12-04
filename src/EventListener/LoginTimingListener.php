<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Égalise le temps de réponse d'une connexion à email inconnu : un hachage factice est calculé
 * avec le même hasher, pour qu'on ne puisse pas distinguer « email inconnu » de « mauvais mot de passe ».
 */
final class LoginTimingListener
{
    public function __construct(private readonly PasswordHasherFactoryInterface $hasherFactory)
    {
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        if (!$exception instanceof UserNotFoundException && !$exception->getPrevious() instanceof UserNotFoundException) {
            return;
        }

        $this->hasherFactory->getPasswordHasher(User::class)->hash('mot-de-passe-factice-pour-egaliser-le-temps');
    }
}
