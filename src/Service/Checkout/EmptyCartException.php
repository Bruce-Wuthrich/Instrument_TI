<?php

declare(strict_types=1);

namespace App\Service\Checkout;

/** Le panier est vide : aucune commande ne peut être créée. */
final class EmptyCartException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Votre panier est vide.');
    }
}
