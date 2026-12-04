<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Order;
use App\Service\Payment\OrderConfirmationMailer;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Effets de la transition `pay` (CLAUDE.md §4.3), exécutés dans la transaction du `PaymentProcessor`
 * (commande et produits déjà verrouillés) : décrément des stocks et date de paiement.
 * L'email est seulement mémorisé ; il partira après le commit.
 */
final class OrderPaidSubscriber
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly OrderConfirmationMailer $confirmationMailer,
    ) {
    }

    #[AsEventListener(event: 'workflow.order_process.completed.pay')]
    public function onPaid(CompletedEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof Order) {
            return;
        }

        foreach ($order->getItems() as $item) {
            $item->getProduct()?->decreaseStock($item->getQuantity());
        }

        $order->markPaidAt(\DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->confirmationMailer->remember($order);
    }
}
