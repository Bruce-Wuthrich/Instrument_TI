<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Product;
use App\Repository\ProductRepository;
use App\Service\CartService;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/** Choix de la quantité et ajout au panier depuis la fiche produit. */
#[AsLiveComponent]
final class AddToCartButtonComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /** UUID du produit : non modifiable par le client (valeur signée par le checksum Live). */
    #[LiveProp]
    public string $productId = '';

    /** Modifiable par le client, donc toujours revalidée côté serveur (CartService borne au stock). */
    #[LiveProp(writable: true)]
    public int $quantity = 1;

    #[LiveProp]
    public string $message = '';

    #[LiveProp]
    public bool $success = false;

    public function __construct(
        private readonly ProductRepository $products,
        private readonly CartService $cart,
    ) {
    }

    /** Produit publié, ou null (supprimé, dépublié ou UUID invalide). */
    public function getProduct(): ?Product
    {
        return $this->products->findOnePublished($this->productId);
    }

    public function isAvailable(): bool
    {
        return ($this->getProduct()?->getStock() ?? 0) > 0;
    }

    #[LiveAction]
    public function add(): void
    {
        $product = $this->getProduct();
        $this->success = false;

        if (null === $product || $product->getStock() <= 0) {
            $this->message = 'Ce produit n\'est plus disponible.';

            return;
        }

        $requested = max(1, $this->quantity);
        $added = $this->cart->add($product, $requested);
        $this->quantity = 1;

        if (0 === $added) {
            $this->message = 'Vous avez déjà ajouté tout le stock disponible de ce produit.';

            return;
        }

        $this->success = true;
        $this->message = $added < $requested
            ? sprintf('%d exemplaire(s) ajouté(s) : stock disponible atteint.', $added)
            : sprintf('%d exemplaire(s) ajouté(s) au panier.', $added);

        $this->emit('cart:updated');
    }
}
