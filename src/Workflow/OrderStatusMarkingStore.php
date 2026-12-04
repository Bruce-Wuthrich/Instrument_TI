<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\Order;
use App\Enum\OrderStatus;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\MarkingStore\MarkingStoreInterface;

/**
 * Marking store du workflow `order_process` (ADR 0005).
 *
 * Lit `Order::getStatus()` et écrit la propriété privée `status` par réflexion, comme le fait
 * l'hydratation Doctrine : l'entité n'expose aucun setter public de statut, seul le workflow
 * peut donc le modifier.
 */
final class OrderStatusMarkingStore implements MarkingStoreInterface
{
    public function getMarking(object $subject): Marking
    {
        $this->assertOrder($subject);

        return new Marking([$subject->getStatus()->value => 1]);
    }

    /** @param array<string, mixed> $context */
    public function setMarking(object $subject, Marking $marking, array $context = []): void
    {
        $this->assertOrder($subject);

        $places = array_keys($marking->getPlaces());
        if (1 !== \count($places)) {
            throw new \LogicException(sprintf('Une commande ne peut occuper qu\'une seule place (%d reçues).', \count($places)));
        }

        $property = new \ReflectionProperty(Order::class, 'status');
        $property->setValue($subject, OrderStatus::from((string) $places[0]));
    }

    /** @phpstan-assert Order $subject */
    private function assertOrder(object $subject): void
    {
        if (!$subject instanceof Order) {
            throw new \InvalidArgumentException(sprintf('Le workflow « order_process » ne gère que %s, %s reçu.', Order::class, $subject::class));
        }
    }
}
