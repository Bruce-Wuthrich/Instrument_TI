<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentResult;
use App\Payment\PaymentStatus;
use App\Workflow\BlockerMessageFactory;
use App\Workflow\OrderGuardSubscriber;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Applique l'issue d'un paiement à une commande (ADR 0005, étape 10).
 *
 * Succès : dans une transaction, verrou `PESSIMISTIC_WRITE` sur la commande puis sur ses produits
 * (ordre d'UUID croissant, pour éviter les interblocages), contrôle `can('pay')`, référence de
 * paiement, `apply('pay')`. Le stock et la date de paiement sont gérés par `OrderPaidSubscriber` ;
 * l'email part après le commit.
 */
class PaymentProcessor
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly OrderConfirmationMailer $confirmationMailer,
        private readonly BlockerMessageFactory $blockerMessages,
    ) {
    }

    public function process(Order $order, string $issue): PaymentProcessingResult
    {
        $result = $this->gateway->confirm($order, $issue);

        return match ($result->status) {
            PaymentStatus::Succeeded => $this->pay($order, $result),
            PaymentStatus::Cancelled => $this->cancel($order),
            // Un échec ne change pas l'état : la commande reste payable.
            PaymentStatus::Failed => new PaymentProcessingResult(
                PaymentStatus::Failed,
                applied: false,
                alreadyHandled: OrderStatus::PendingPayment !== $order->getStatus(),
                messages: [new TranslatableMessage($result->reason ?? 'payment.declined_generic')],
            ),
        };
    }

    private function pay(Order $order, PaymentResult $result): PaymentProcessingResult
    {
        try {
            $outcome = $this->entityManager->wrapInTransaction(function () use ($order, $result): PaymentProcessingResult {
                $this->lock($order);

                if (OrderStatus::PendingPayment !== $order->getStatus()) {
                    return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: false, alreadyHandled: true);
                }

                $blockers = $this->orderProcessStateMachine->buildTransitionBlockerList($order, 'pay');
                if (!$this->orderProcessStateMachine->can($order, 'pay')) {
                    $messages = [];
                    foreach ($blockers as $blocker) {
                        // Délai dépassé : un seul message, les éventuels blocages de stock n'ont plus d'intérêt.
                        if (OrderGuardSubscriber::BLOCKER_PAYMENT_EXPIRED === $blocker->getCode()) {
                            return new PaymentProcessingResult(
                                PaymentStatus::Succeeded,
                                applied: false,
                                messages: [$this->blockerMessages->create($blocker)],
                                expired: true,
                            );
                        }
                        $messages[] = $this->blockerMessages->create($blocker);
                    }

                    return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: false, messages: $messages);
                }

                $order->setPaymentReference($result->reference);
                $this->orderProcessStateMachine->apply($order, 'pay');

                return new PaymentProcessingResult(PaymentStatus::Succeeded, applied: true);
            });
        } catch (\Throwable $e) {
            // Rollback : aucun email ne doit rester mémorisé pour une commande non encaissée.
            $this->confirmationMailer->reset();

            throw $e;
        }

        // Après le commit seulement : un échec de transaction n'envoie aucun email.
        $this->confirmationMailer->sendPending();

        return $outcome;
    }

    private function cancel(Order $order): PaymentProcessingResult
    {
        return $this->entityManager->wrapInTransaction(function () use ($order): PaymentProcessingResult {
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            if (OrderStatus::PendingPayment !== $order->getStatus()) {
                return new PaymentProcessingResult(PaymentStatus::Cancelled, applied: false, alreadyHandled: true);
            }

            $this->orderProcessStateMachine->apply($order, 'cancel');

            return new PaymentProcessingResult(PaymentStatus::Cancelled, applied: true);
        });
    }

    /** Verrouille la commande puis ses produits, relus à jour (statut et stock réels). */
    private function lock(Order $order): void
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
}
