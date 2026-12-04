<?php

declare(strict_types=1);

namespace App\Service\Checkout;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Mémorise en session la dernière commande créée (`checkout.last`) pour absorber la double
 * soumission du formulaire : même empreinte de panier + panier désormais vide → on renvoie
 * vers la commande déjà créée au lieu d'afficher une erreur (ADR 0005).
 */
class CheckoutSession
{
    public const SESSION_KEY = 'checkout.last';

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function remember(string $fingerprint, string $orderId): void
    {
        $this->requestStack->getSession()->set(self::SESSION_KEY, ['fingerprint' => $fingerprint, 'order' => $orderId]);
    }

    /** UUID (RFC 4122) de la commande créée avec cette empreinte, ou null. */
    public function findOrderId(string $fingerprint): ?string
    {
        if ('' === $fingerprint) {
            return null;
        }
        $last = $this->requestStack->getSession()->get(self::SESSION_KEY);

        if (\is_array($last) && ($last['fingerprint'] ?? null) === $fingerprint && \is_string($last['order'] ?? null)) {
            return $last['order'];
        }

        return null;
    }
}
