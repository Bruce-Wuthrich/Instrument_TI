<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\Order;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Gardes et effets de bord légers du workflow `order_process` (ADR 0005).
 * Les messages des blocages sont des clés de traduction (domaine `messages`) avec leurs paramètres,
 * traduites à l'affichage. La décrémentation du stock et l'email relèvent de `completed.pay` (étape 10), pas d'ici.
 */
final class OrderGuardSubscriber
{
    /**
     * Total maximal d'une commande, en centimes (colonne INT, l'INSERT échouerait au-delà). Source de vérité unique :
     * le blocage `order.guard.total_too_high` porte ce plafond en centimes (paramètre `max`, entier) ;
     * il est formaté par `PriceFormatter` à l'affichage, dans la langue courante (voir `BlockerMessageFactory`).
     */
    public const MAX_ORDER_TOTAL_IN_CENTS = 2_000_000_000;

    /** Code du blocage `pay` d'une commande dont le délai de paiement est dépassé (ADR 0007). */
    public const BLOCKER_PAYMENT_EXPIRED = 'order_payment_expired';

    public function __construct(private readonly OrderPaymentDeadline $deadline)
    {
    }

    /** Passage en caisse : au moins une ligne et un total strictement positif. */
    #[AsEventListener(event: 'workflow.order_process.guard.checkout')]
    public function guardCheckout(GuardEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof Order) {
            return;
        }

        if ($order->getItems()->isEmpty()) {
            $event->addTransitionBlocker(new TransitionBlocker('order.guard.empty', 'order_empty'));
        }
        if ($order->getTotalInCents() <= 0) {
            $event->addTransitionBlocker(new TransitionBlocker('order.guard.total_invalid', 'order_total_invalid'));
        }
        if ($order->getTotalInCents() > self::MAX_ORDER_TOTAL_IN_CENTS) {
            $event->addTransitionBlocker(new TransitionBlocker('order.guard.total_too_high', 'order_total_too_high', ['max' => self::MAX_ORDER_TOTAL_IN_CENTS]));
        }
    }

    /** Paiement : délai de paiement non dépassé ; chaque produit doit exister, être publié et avoir un stock suffisant. */
    #[AsEventListener(event: 'workflow.order_process.guard.pay')]
    public function guardPay(GuardEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof Order) {
            return;
        }

        if ($this->deadline->isPassed($order)) {
            $event->addTransitionBlocker(new TransitionBlocker('order.guard.payment_expired', self::BLOCKER_PAYMENT_EXPIRED));
        }

        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            $name = $item->getProductName();

            if (null === $product) {
                $event->addTransitionBlocker(new TransitionBlocker('order.guard.product_missing', 'product_missing', ['name' => $name]));
            } elseif (!$product->isPublished()) {
                $event->addTransitionBlocker(new TransitionBlocker('order.guard.product_unpublished', 'product_unpublished', ['name' => $name]));
            } elseif ($product->getStock() < $item->getQuantity()) {
                $event->addTransitionBlocker(new TransitionBlocker(
                    'order.guard.out_of_stock',
                    'product_out_of_stock',
                    ['name' => $name, 'requested' => $item->getQuantity(), 'available' => $product->getStock()],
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
