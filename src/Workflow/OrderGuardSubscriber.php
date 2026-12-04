<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\Order;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Gardes et effets de bord légers du workflow `order_process` (ADR 0005).
 * La décrémentation du stock et l'email relèvent de `completed.pay` (étape 10), pas d'ici.
 */
final class OrderGuardSubscriber
{
    /** Total maximal d'une commande : 20 000 000 € (colonne INT, l'INSERT échouerait au-delà). */
    public const MAX_ORDER_TOTAL_IN_CENTS = 2_000_000_000;

    /** Passage en caisse : au moins une ligne et un total strictement positif. */
    #[AsEventListener(event: 'workflow.order_process.guard.checkout')]
    public function guardCheckout(GuardEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof Order) {
            return;
        }

        if ($order->getItems()->isEmpty()) {
            $event->addTransitionBlocker(new TransitionBlocker('La commande ne contient aucun article.', 'order_empty'));
        }
        if ($order->getTotalInCents() <= 0) {
            $event->addTransitionBlocker(new TransitionBlocker('Le total de la commande doit être strictement positif.', 'order_total_invalid'));
        }
        if ($order->getTotalInCents() > self::MAX_ORDER_TOTAL_IN_CENTS) {
            $event->addTransitionBlocker(new TransitionBlocker('Le total de la commande ne peut pas dépasser 20 000 000 €. Réduisez les quantités ou scindez votre commande.', 'order_total_too_high'));
        }
    }

    /** Paiement : chaque produit doit exister, être publié et avoir un stock suffisant. */
    #[AsEventListener(event: 'workflow.order_process.guard.pay')]
    public function guardPay(GuardEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof Order) {
            return;
        }

        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            $name = $item->getProductName();

            if (null === $product) {
                $event->addTransitionBlocker(new TransitionBlocker(sprintf('« %s » n\'existe plus au catalogue.', $name), 'product_missing'));
            } elseif (!$product->isPublished()) {
                $event->addTransitionBlocker(new TransitionBlocker(sprintf('« %s » n\'est plus disponible à la vente.', $name), 'product_unpublished'));
            } elseif ($product->getStock() < $item->getQuantity()) {
                $event->addTransitionBlocker(new TransitionBlocker(
                    sprintf('Stock insuffisant pour « %s » (%d demandé, %d disponible).', $name, $item->getQuantity(), $product->getStock()),
                    'product_out_of_stock',
                ));
            }
        }
    }

    /** Toute transition aboutie met à jour la date de modification. */
    #[AsEventListener(event: 'workflow.order_process.entered')]
    public function touchOrder(EnteredEvent $event): void
    {
        $order = $event->getSubject();
        if ($order instanceof Order) {
            $order->touch();
        }
    }
}
