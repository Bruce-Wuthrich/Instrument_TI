<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Identifiant de l'instance de l'application (ADR 0010, révision 1, P1), posé en métadonnée `app_instance` des
 * sessions Checkout et vérifié à la réception du webhook : plusieurs environnements peuvent partager un compte Stripe
 * de test (`stripe listen` relaie tous les événements du compte), chacun ne doit traiter que ses propres paiements.
 *
 * Valeur de `APP_STRIPE_INSTANCE` si renseignée ; sinon un hachage court de `DEFAULT_URI` (donc propre à l'URL publique).
 */
final class StripeInstance
{
    public function __construct(
        #[Autowire('%env(default::APP_STRIPE_INSTANCE)%')]
        private readonly ?string $configured,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $defaultUri,
    ) {
    }

    public function id(): string
    {
        $configured = null === $this->configured ? '' : trim($this->configured);
        if ('' !== $configured) {
            // Métadonnée Stripe : valeur de 500 caractères au plus ; on reste court et sans caractère de contrôle.
            return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $configured), 0, 40);
        }

        return 'u-'.substr(hash('sha256', rtrim(strtolower($this->defaultUri), '/')), 0, 12);
    }
}
