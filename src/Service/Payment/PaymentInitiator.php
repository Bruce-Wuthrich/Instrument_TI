<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentOrderNotPendingException;
use App\Payment\PaymentUnavailableException;
use App\Workflow\BlockerMessageFactory;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Démarre un paiement avec la passerelle active (ADR 0010, §5) et renvoie l'URL de redirection.
 *
 * Le pré-contrôle de la garde `pay` n'est pas autoritaire (la garde sous verrou du paiement l'est) : il évite
 * seulement de créer une session de paiement pour un paiement voué au remboursement.
 */
class PaymentInitiator
{
    public function __construct(
        private readonly PaymentAvailability $availability,
        private readonly PaymentGatewayInterface $gateway,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly BlockerMessageFactory $blockerMessages,
    ) {
    }

    /**
     * @throws NotFoundHttpException           paiement en ligne désactivé
     * @throws PaymentBlockedException         garde `pay` bloquée (messages traduisibles)
     * @throws PaymentUnavailableException     passerelle indisponible (motif en liste blanche)
     * @throws PaymentOrderNotPendingException commande payée ou annulée entre-temps
     */
    public function start(Order $order): string
    {
        if (!$this->availability->isAvailable()) {
            throw new NotFoundHttpException('Le paiement en ligne est désactivé.');
        }

        if (!$this->orderProcessStateMachine->can($order, 'pay')) {
            $messages = [];
            foreach ($this->orderProcessStateMachine->buildTransitionBlockerList($order, 'pay') as $blocker) {
                $messages[] = $this->blockerMessages->create($blocker);
            }

            throw new PaymentBlockedException($messages);
        }

        return $this->gateway->initiate($order);
    }
}
