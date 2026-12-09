<?php

declare(strict_types=1);

namespace App\Service\Checkout;

/** Le panier est vide : aucune commande ne peut être créée (message : clé `checkout.empty_cart`). */
final class EmptyCartException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('checkout.empty_cart');
    }
}
