<?php

declare(strict_types=1);

namespace App\Service\Checkout;

use Symfony\Component\Translation\TranslatableMessage;

/** Le panier a changé (ou a été corrigé) depuis l'affichage du récapitulatif. */
final class CartChangedException extends \RuntimeException
{
    public const MESSAGE_KEY = 'checkout.cart_changed';

    /** @param list<TranslatableMessage> $notices messages de correction du panier à afficher au client */
    public function __construct(public readonly array $notices = [])
    {
        parent::__construct(self::MESSAGE_KEY);
    }

    /** Message destiné au client (à traduire à l'affichage). */
    public function translatableMessage(): TranslatableMessage
    {
        return new TranslatableMessage(self::MESSAGE_KEY);
    }
}
