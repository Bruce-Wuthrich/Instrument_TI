<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Dto\CartLine;
use App\Service\CartService;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/** Page panier : lignes, quantités modifiables, suppression, total. */
#[AsLiveComponent]
final class CartLiveComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /**
     * Quantités saisies, indexées par UUID produit. Modifiables par le client : chaque valeur
     * est revalidée par CartService (UUID présent dans le panier, bornée au stock).
     *
     * @var array<string, int>
     */
    #[LiveProp(writable: true)]
    public array $quantities = [];

    /**
     * Messages déjà traduits (dans la langue de la requête).
     *
     * @var list<string>
     */
    #[LiveProp]
    public array $notices = [];

    /** @var list<CartLine> */
    private array $lines = [];

    private int $totalInCents = 0;

    /** Vrai si une action a déjà resynchronisé `quantities` avec la session durant cette requête. */
    private bool $actionDone = false;

    public function __construct(
        private readonly CartService $cart,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @return list<CartLine> */
    public function getLines(): array
    {
        return $this->lines;
    }

    public function getTotalInCents(): int
    {
        return $this->totalInCents;
    }

    #[PostMount]
    public function postMount(): void
    {
        $this->load();
    }

    #[PreReRender]
    public function preReRender(): void
    {
        if (!$this->actionDone) {
            $this->notices = [];
            $this->applyPostedQuantities();
        }
        $this->load();
    }

    /**
     * Saisie directe d'une quantité : le champ envoie une mise à jour imbriquée `quantities.<uuid>`, pour
     * laquelle le hook `onUpdated` ne se déclenche pas. On compare donc les quantités reçues à celles de la
     * session lors du rendu (sauf si une action vient de s'exécuter et de les resynchroniser).
     * Revalidation serveur : UUID présent dans le panier, plafond au stock, ≤ 0 = suppression.
     */
    private function applyPostedQuantities(): void
    {
        $current = [];
        foreach ($this->cart->getItems() as $line) {
            $current[$line->product->getId()->toRfc4122()] = $line->quantity;
        }

        $changed = false;
        foreach ($this->quantities as $id => $posted) {
            $id = (string) $id;
            if (!isset($current[$id]) || !is_numeric($posted) || (int) $posted === $current[$id]) {
                continue;
            }
            $changed = true;
            $effective = $this->cart->setQuantity($id, (int) $posted);
            if ($effective > 0 && $effective < (int) $posted) {
                $this->notices[] = $this->translator->trans('cart.notice.reduced_to_stock');
            }
        }
        if ($changed) {
            $this->emit('cart:updated');
        }
    }

    #[LiveAction]
    public function increment(#[LiveArg] string $id): void
    {
        $this->changeBy($id, 1);
    }

    #[LiveAction]
    public function decrement(#[LiveArg] string $id): void
    {
        $this->changeBy($id, -1);
    }

    #[LiveAction]
    public function remove(#[LiveArg] string $id): void
    {
        $this->notices = [];
        $this->cart->remove($id);
        $this->finishAction();
    }

    #[LiveAction]
    public function clear(): void
    {
        $this->notices = [];
        $this->cart->clear();
        $this->finishAction();
    }

    private function changeBy(string $id, int $delta): void
    {
        $this->notices = [];
        $before = $this->currentQuantity($id);
        $effective = $this->cart->setQuantity($id, $before + $delta);
        if ($delta > 0 && $before > 0 && $effective <= $before) {
            $this->notices[] = $this->translator->trans('cart.notice.max_stock');
        }
        $this->finishAction();
    }

    private function finishAction(): void
    {
        $this->actionDone = true;
        $this->emit('cart:updated');
    }

    /** Quantité actuelle en session (source de vérité), pas celle envoyée par le client. */
    private function currentQuantity(string $id): int
    {
        foreach ($this->cart->getItems() as $line) {
            if ($line->product->getId()->toRfc4122() === $id) {
                return $line->quantity;
            }
        }

        return 0;
    }

    private function load(): void
    {
        $this->lines = $this->cart->getItems();
        $this->notices = array_merge(
            $this->notices,
            array_map(fn (TranslatableMessage $notice): string => $notice->trans($this->translator), $this->cart->consumeNotices()),
        );
        $this->quantities = [];
        $this->totalInCents = 0;
        foreach ($this->lines as $line) {
            $this->quantities[$line->product->getId()->toRfc4122()] = $line->quantity;
            $this->totalInCents += $line->subtotalInCents;
        }
    }
}
