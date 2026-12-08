<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\Order;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Transitions de commande déclenchées depuis le back-office, uniquement via le workflow `order_process`.
 *
 * Seules `ship`, `refund` et `cancel` sont autorisées : `pay` relève du `PaymentProcessor` (stock, email,
 * verrous) et `checkout` du passage en caisse. Le remboursement ne remet PAS le stock en vente.
 */
class OrderTransitionHandler
{
    /** @var array<string, string> transition => message de succès */
    public const TRANSITIONS = [
        'ship' => 'La commande a été marquée comme expédiée.',
        'refund' => 'La commande a été remboursée (le stock n\'est pas remis en vente automatiquement).',
        'cancel' => 'La commande a été annulée.',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly AdminAuditLogger $auditLogger,
    ) {
    }

    /**
     * @return string message de succès
     *
     * @throws OrderTransitionException transition non autorisée ou impossible dans l'état actuel
     */
    public function apply(Order $order, string $transition): string
    {
        if (!isset(self::TRANSITIONS[$transition])) {
            throw new OrderTransitionException('Cette transition n\'est pas disponible depuis le back-office.');
        }

        // Pas d'exception dans la transaction (elle fermerait l'EntityManager) : l'échec est renvoyé.
        $from = null;
        $error = $this->entityManager->wrapInTransaction(function () use ($order, $transition, &$from): ?string {
            // Verrou et relecture : le statut réel peut avoir changé (paiement concurrent).
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            if (!$this->orderProcessStateMachine->can($order, $transition)) {
                return sprintf('Transition impossible : la commande est actuellement « %s ».', $order->getStatus()->label());
            }

            $from = $order->getStatus();
            $this->orderProcessStateMachine->apply($order, $transition);

            return null;
        });

        if (null !== $error) {
            throw new OrderTransitionException($error);
        }

        $this->auditLogger->log('order.transition', 'Order', $order->getId()->toRfc4122(), [
            'transition' => $transition,
            'from' => $from?->value,
            'to' => $order->getStatus()->value,
        ]);

        return self::TRANSITIONS[$transition];
    }

    public function can(Order $order, string $transition): bool
    {
        return isset(self::TRANSITIONS[$transition]) && $this->orderProcessStateMachine->can($order, $transition);
    }
}
