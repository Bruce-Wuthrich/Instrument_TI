<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Garde-fou des comptes de démo : empêche de charger les fixtures avec un mot de passe public
 * (« password ») sur un environnement exposé.
 *
 * Règles : refus si l'environnement est `prod` ; refus aussi si le mot de passe vaut « password » ou fait
 * moins de 12 caractères dès que l'on n'est pas en dev / test, ou que le mode strict (`DEMO_STRICT=1`) est actif.
 * Le mode strict couvre le service `demo` de la préproduction, qui tourne en `APP_ENV=dev` (bundle de fixtures).
 */
final readonly class DemoPasswordGuard
{
    public const FORBIDDEN_PASSWORD = 'password';
    public const MIN_LENGTH = 12;

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire(env: 'DEMO_PASSWORD')]
        private string $password,
        #[Autowire(env: 'bool:default::DEMO_STRICT')]
        private bool $strict = false,
    ) {
    }

    /** Mot de passe en clair des comptes de démo, après contrôle. */
    public function password(): string
    {
        $this->assertAllowed();

        return $this->password;
    }

    /** @throws \RuntimeException si le chargement des comptes de démo est interdit dans ce contexte */
    public function assertAllowed(): void
    {
        if ('prod' === $this->environment) {
            throw new \RuntimeException('Chargement des fixtures refusé : APP_ENV=prod. Les comptes de démo ne doivent jamais exister en production.');
        }

        $relaxed = \in_array($this->environment, ['dev', 'test'], true) && !$this->strict;
        if ($relaxed) {
            return;
        }

        if (self::FORBIDDEN_PASSWORD === $this->password || mb_strlen($this->password) < self::MIN_LENGTH) {
            throw new \RuntimeException(sprintf('Chargement des fixtures refusé : définir DEMO_PASSWORD (%d caractères minimum, différent de « %s ») hors dev/test ou en mode strict.', self::MIN_LENGTH, self::FORBIDDEN_PASSWORD));
        }
    }
}
