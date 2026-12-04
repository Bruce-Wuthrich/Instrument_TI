<?php

declare(strict_types=1);

namespace App\Service\Checkout;

/** Le panier a changé (ou a été corrigé) depuis l'affichage du récapitulatif. */
final class CartChangedException extends \RuntimeException
{
    /** @param list<string> $notices messages de correction du panier à afficher au client */
    public function __construct(public readonly array $notices = [])
    {
        parent::__construct('Votre panier a été modifié depuis l\'affichage du récapitulatif : vérifiez-le avant de valider.');
    }
}
