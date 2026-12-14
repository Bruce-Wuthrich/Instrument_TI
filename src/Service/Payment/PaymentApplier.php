<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\PaymentStatus;
use App\Workflow\BlockerMessageFactory;
use App\Workflow\OrderGuardSubscriber;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Application d'un paiement encaissé à une commande (ADR 0010 §4), commune aux chemins factice et Stripe.
 *
 * Sans transaction propre : à appeler dans `wrapInTransaction()`, après `lockOrderAndProducts()`.
 * Le stock, `paidAt` et l'email sont gérés par `OrderPaidSubscriber` (`completed.pay`).
 */
class PaymentApplier
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly BlockerMessageFactory $blockerMessages,
    ) {
    }

    /** Verrouille la commande puis ses produits (UUID croissant), relus à jour (statut et stock réels). */
    public function lockOrderAndProducts(Order $order): void
    {
        $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

        $products = [];
        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            if (null !== $product) {
                $products[$product->getId()->toRfc4122()] = $product;
            }
        }
        ksort($products);

        foreach ($products as $product) {
            $this->entityManager->refresh($product, LockMode::PESSIMISTIC_WRITE);
        }
    }

    public function apply(Order $order, PaymentCapture $capture): PaymentProcessingResult
    {
        if (OrderStatus::PendingPayment !== $order->getStatus()) {
            return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: false, alreadyHandled: true);
        }

        if (!$this->orderProcessStateMachine->can($order, 'pay')) {
            $messages = [];
            $codes = [];
            $expired = false;
            foreach ($this->orderProcessStateMachine->buildTransitionBlockerList($order, 'pay') as $blocker) {
                $codes[] = $blocker->getCode();
                // Délai dépassé : un seul message, les éventuels blocages de stock n'ont plus d'intérêt.
                if (OrderGuardSubscriber::BLOCKER_PAYMENT_EXPIRED === $blocker->getCode()) {
                    $expired = true;
                    $messages = [$this->blockerMessages->create($blocker)];
                    break;
                }
                $messages[] = $this->blockerMessages->create($blocker);
            }

            return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: false, messages: $messages, expired: $expired, blockerCodes: $codes);
        }

        $order->recordPayment($capture->provider, $capture->reference, $capture->stripeCheckoutSessionId);
        $this->orderProcessStateMachine->apply($order, 'pay');

        return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: true);
    }
}
