<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Compteur d'échecs du mot de passe actuel, partagé par les pages « profil » et « mot de passe » (clé = utilisateur).
 * Ne consomme que sur un échec réel de vérification ; épuisé, les pages refusent les POST sans vérifier le mot de passe.
 */
final class PasswordAttemptGuard
{
    public function __construct(
        #[Autowire(service: 'limiter.account_password_failures')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** État du compteur sans le consommer (0 jeton demandé). */
    public function status(User $user): RateLimit
    {
        return $this->limiter->create($this->key($user))->consume(0);
    }

    public function isLocked(User $user): bool
    {
        return 0 === $this->status($user)->getRemainingTokens();
    }

    public function registerFailure(User $user): void
    {
        $this->limiter->create($this->key($user))->consume();
    }

    private function key(User $user): string
    {
        return 'user:'.$user->getId()->toRfc4122();
    }
}
