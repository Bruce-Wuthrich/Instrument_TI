<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Service\CartService;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/** Compteur du panier dans l'en-tête, rafraîchi par l'événement `cart:updated`. */
#[AsLiveComponent]
final class CartCounterComponent
{
    use DefaultActionTrait;

    public function __construct(private readonly CartService $cart)
    {
    }

    public function getCount(): int
    {
        return $this->cart->getTotalQuantity();
    }

    /** Ne fait rien : l'écoute de l'événement suffit à déclencher un nouveau rendu. */
    #[LiveListener('cart:updated')]
    public function onCartUpdated(): void
    {
    }
}
