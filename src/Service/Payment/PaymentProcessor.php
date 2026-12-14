<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\FakePaymentGateway;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use App\Payment\PaymentResult;
use App\Payment\PaymentStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Chemin factice d'application d'une issue de paiement (ADR 0005, ADR 0010 §4).
 *
 * Succès : transaction { verrous (commande puis produits), `PaymentApplier::apply()` } ; l'email part
 * après le commit. Le chemin Stripe passe par le webhook signé, jamais par cette classe.
 */
class PaymentProcessor
{
    public function __construct(
        private readonly FakePaymentGateway $gateway,
        private readonly PaymentGatewayRegistry $registry,
        private readonly PaymentApplier $applier,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly OrderConfirmationMailer $confirmationMailer,
    ) {
    }

    public function process(Order $order, string $issue): PaymentProcessingResult
    {
        // Défense en profondeur : avec Stripe actif, l'issue ne peut pas venir d'un client.
        if (PaymentProvider::Fake !== $this->registry->activeProvider()) {
            throw new \LogicException('Le traitement d\'une issue de paiement n\'est possible qu\'avec la passerelle factice.');
        }

        $result = $this->gateway->confirm($order, $issue);

        return match ($result->status) {
            PaymentStatus::Succeeded => $this->pay($order, $result),
            PaymentStatus::Cancelled => $this->cancel($order),
            // Un échec ne change pas l'état : la commande reste payable.
            PaymentStatus::Failed => new PaymentProcessingResult(
                PaymentStatus::Failed,
                applied: false,
                alreadyHandled: OrderStatus::PendingPayment !== $order->getStatus(),
                messages: [new TranslatableMessage(($result->reason ?? PaymentFailureReason::DeclinedGeneric)->translationKey())],
            ),
        };
    }

    private function pay(Order $order, PaymentResult $result): PaymentProcessingResult
    {
        try {
            $outcome = $this->entityManager->wrapInTransaction(function () use ($order, $result): PaymentProcessingResult {
                $this->applier->lockOrderAndProducts($order);

                return $this->applier->apply($order, new PaymentCapture(PaymentProvider::Fake, (string) $result->reference));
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
}
