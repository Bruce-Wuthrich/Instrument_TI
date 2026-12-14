<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Message flash d'une commande non payable (délai dépassé ou plus en attente), partagé par les contrôleurs de paiement. */
final class NotPayableNotifier
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
        private readonly OrderPaymentDeadline $deadline,
    ) {
    }

    public function notify(Order $order): void
    {
        $session = $this->requestStack->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        if (OrderStatus::PendingPayment === $order->getStatus() && $this->deadline->isPassed($order)) {
            $session->getFlashBag()->add('error', $this->translator->trans('order.guard.payment_expired'));
        } else {
            $session->getFlashBag()->add('info', $this->translator->trans('payment.flash.not_pending'));
        }
    }
}
