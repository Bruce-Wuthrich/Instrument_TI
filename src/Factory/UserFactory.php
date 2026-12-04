<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * Fabrique d'utilisateurs. Le mot de passe en clair (`plainPassword`, « password » par défaut,
 * DEV UNIQUEMENT) est haché avec le hasher de Symfony : seul le hash est persisté.
 *
 * @extends PersistentObjectFactory<User>
 */
final class UserFactory extends PersistentObjectFactory
{
    public const DEMO_PASSWORD = 'password';

    public function __construct(private readonly UserPasswordHasherInterface $passwordHasher)
    {
        parent::__construct();
    }

    public static function class(): string
    {
        return User::class;
    }

    public function admin(): static
    {
        return $this->with(['roles' => ['ROLE_ADMIN']]);
    }

    protected function defaults(): array|callable
    {
        return [
            'email' => self::faker()->unique()->safeEmail(),
            'firstName' => self::faker()->firstName(),
            'lastName' => self::faker()->lastName(),
            'plainPassword' => self::DEMO_PASSWORD,
            'roles' => [],
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $attributes): User {
            $user = new User($attributes['email'], $attributes['firstName'], $attributes['lastName']);
            $user->setRoles($attributes['roles']);
            $user->setPassword($this->passwordHasher->hashPassword($user, $attributes['plainPassword']));

            return $user;
        });
    }
}
