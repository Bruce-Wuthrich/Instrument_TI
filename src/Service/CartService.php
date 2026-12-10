<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CartLine;
use App\Entity\Product;
use App\I18n\CurrentLocale;
use App\Repository\ProductRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Panier actif, stocké en session sous la forme `[productUuid (RFC 4122) => quantité (int)]`.
 *
 * Les règles (produit publié, quantité bornée à [1, stock]) sont appliquées ici, jamais dans
 * les contrôleurs ni les templates. Les montants sont des centimes entiers.
 */
class CartService
{
    public const SESSION_KEY = 'cart';

    /** @var list<TranslatableMessage> Messages (clés de traduction) produits lors des corrections automatiques (retraits, quantités réduites). */
    private array $notices = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ProductRepository $products,
        private readonly CurrentLocale $currentLocale,
    ) {
    }

    /**
     * Ajoute `$quantity` exemplaires, dans la limite du stock restant.
     *
     * @return int quantité réellement ajoutée (0 si produit non publié, rupture ou stock déjà atteint)
     */
    public function add(Product $product, int $quantity): int
    {
        if ($quantity <= 0 || !$product->isPublished() || $product->getStock() <= 0) {
            return 0;
        }

        $key = $product->getId()->toRfc4122();
        $cart = $this->read();
        $current = $cart[$key] ?? 0;
        $target = min($current + $quantity, $product->getStock());

        $cart[$key] = $target;
        $this->write($cart);

        return $target - $current;
    }

    /**
     * Fixe la quantité d'une ligne existante (≤ 0 : suppression ; plafonnée au stock).
     *
     * @return int quantité effective après application (0 si la ligne n'existe plus)
     */
    public function setQuantity(string $productId, int $quantity): int
    {
        $cart = $this->read();
        if (!Uuid::isValid($productId) || !isset($cart[Uuid::fromString($productId)->toRfc4122()])) {
            return 0;
        }
        $key = Uuid::fromString($productId)->toRfc4122();

        if ($quantity <= 0) {
            $this->remove($key);

            return 0;
        }

        $product = $this->products->findPublishedByIds([$key])[$key] ?? null;
        if (null === $product || $product->getStock() <= 0) {
            $this->remove($key);

            return 0;
        }

        $effective = min($quantity, $product->getStock());
        $cart[$key] = $effective;
        $this->write($cart);

        return $effective;
    }

    public function remove(string $productId): void
    {
        if (!Uuid::isValid($productId)) {
            return;
        }
        $cart = $this->read();
        unset($cart[Uuid::fromString($productId)->toRfc4122()]);
        $this->write($cart);
    }

    public function clear(): void
    {
        $this->requestStack->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * Lignes résolues en une seule requête. Corrige la session au passage : produit supprimé,
     * dépublié ou épuisé → retiré ; quantité supérieure au stock → réduite (messages dans `consumeNotices()`).
     *
     * @return list<CartLine>
     */
    public function getItems(): array
    {
        $cart = $this->read();
        if ([] === $cart) {
            return [];
        }

        $found = $this->products->findPublishedByIds(array_keys($cart));
        $lines = [];
        $clean = [];
        $deleted = 0;

        foreach ($cart as $key => $quantity) {
            $product = $found[$key] ?? null;
            if (null === $product) {
                // Non publié (nom connu via une requête de repli) ou supprimé (message groupé).
                $name = $this->products->find(Uuid::fromString($key))?->getLocalizedName($this->currentLocale->get());
                if (null !== $name) {
                    $this->notices[] = new TranslatableMessage('cart.notice.unavailable', ['name' => $name]);
                } else {
                    ++$deleted;
                }
                continue;
            }
            if ($product->getStock() <= 0) {
                $this->notices[] = new TranslatableMessage('cart.notice.sold_out', ['name' => $product->getLocalizedName($this->currentLocale->get())]);
                continue;
            }
            if ($quantity > $product->getStock()) {
                $quantity = $product->getStock();
                $this->notices[] = new TranslatableMessage('cart.notice.quantity_reduced', ['name' => $product->getLocalizedName($this->currentLocale->get()), 'quantity' => $quantity]);
            }
            $clean[$key] = $quantity;
            $lines[] = new CartLine($product, $quantity);
        }

        if ($deleted > 0) {
            $this->notices[] = new TranslatableMessage('cart.notice.deleted', ['count' => $deleted]);
        }

        if ($clean !== $cart) {
            $this->write($clean);
        }

        return $lines;
    }

    /**
     * Empreinte du contenu du panier (produits, quantités et prix en centimes, triés par UUID).
     * Postée avec le formulaire de commande pour détecter toute modification entre l'affichage
     * du récapitulatif et la validation (ADR 0005). Panier vide : chaîne vide.
     */
    public function fingerprint(): string
    {
        $triplets = array_map(
            static fn (CartLine $l): string => sprintf('%s:%d:%d', $l->product->getId()->toRfc4122(), $l->quantity, $l->product->getPriceInCents()),
            $this->getItems(),
        );
        if ([] === $triplets) {
            return '';
        }
        sort($triplets, SORT_STRING);

        return hash('sha256', implode('|', $triplets));
    }

    public function getTotalInCents(): int
    {
        return array_sum(array_map(static fn (CartLine $l): int => $l->subtotalInCents, $this->getItems()));
    }

    public function getTotalQuantity(): int
    {
        return array_sum(array_map(static fn (CartLine $l): int => $l->quantity, $this->getItems()));
    }

    /**
     * Retourne puis vide les messages de correction accumulés (à traduire à l'affichage).
     *
     * @return list<TranslatableMessage>
     */
    public function consumeNotices(): array
    {
        $notices = $this->notices;
        $this->notices = [];

        return $notices;
    }

    /**
     * Contenu de la session, assaini (clés UUID valides, quantités entières positives).
     * Ne démarre pas de session pour un visiteur qui n'en a pas.
     *
     * @return array<string, int>
     */
    private function read(): array
    {
        $session = $this->session();
        if (!$session->isStarted() && !$this->requestStack->getCurrentRequest()?->hasPreviousSession()) {
            return [];
        }

        $raw = $session->get(self::SESSION_KEY, []);
        if (!\is_array($raw)) {
            return [];
        }

        $cart = [];
        foreach ($raw as $key => $quantity) {
            if (\is_string($key) && Uuid::isValid($key) && \is_int($quantity) && $quantity > 0) {
                $cart[$key] = $quantity;
            }
        }

        return $cart;
    }

    /** @param array<string, int> $cart */
    private function write(array $cart): void
    {
        if ([] === $cart) {
            $this->clear();

            return;
        }
        $this->session()->set(self::SESSION_KEY, $cart);
    }

    private function session(): SessionInterface
    {
        return $this->requestStack->getSession();
    }
}
