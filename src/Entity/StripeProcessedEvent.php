<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AutoRefundReason;
use App\Enum\StripeEventOutcome;
use App\Payment\RefundStatus;
use App\Repository\StripeProcessedEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Événement Stripe déjà traité (idempotence du webhook, ADR 0010 §13). Aucune donnée personnelle.
 * `order` est nul si la commande est introuvable (le motif est alors `order_not_found`).
 */
#[ORM\Entity(repositoryClass: StripeProcessedEventRepository::class)]
#[ORM\Table(name: 'stripe_processed_events')]
#[ORM\UniqueConstraint(name: 'uniq_stripe_processed_events_event_id', columns: ['event_id'])]
#[ORM\Index(name: 'idx_stripe_processed_events_order', columns: ['order_id'])]
class StripeProcessedEvent
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $eventId;

    #[ORM\Column(type: Types::STRING, length: 100)]
    private string $eventType;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(name: 'order_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Order $order;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $checkoutSessionId = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $paymentIntentId = null;

    #[ORM\Column(type: Types::STRING, length: 20, enumType: StripeEventOutcome::class)]
    private StripeEventOutcome $outcome;

    #[ORM\Column(type: Types::STRING, length: 30, nullable: true, enumType: AutoRefundReason::class)]
    private ?AutoRefundReason $refundReason = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $refundId = null;

    /** Statut du remboursement chez Stripe (seul `succeeded` mène à `refunded`). */
    #[ORM\Column(type: Types::STRING, length: 20, nullable: true, enumType: RefundStatus::class)]
    private ?RefundStatus $refundStatus = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $eventId, string $eventType, ?Order $order, StripeEventOutcome $outcome)
    {
        $this->id = new UuidV7();
        $this->eventId = $eventId;
        $this->eventType = $eventType;
        $this->order = $order;
        $this->outcome = $outcome;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function getCheckoutSessionId(): ?string
    {
        return $this->checkoutSessionId;
    }

    public function getPaymentIntentId(): ?string
    {
        return $this->paymentIntentId;
    }

    /** Références Stripe de l'événement (sans donnée personnelle). */
    public function withStripeReferences(?string $checkoutSessionId, ?string $paymentIntentId): static
    {
        $this->checkoutSessionId = $checkoutSessionId;
        $this->paymentIntentId = $paymentIntentId;
        $this->touch();

        return $this;
    }

    public function getOutcome(): StripeEventOutcome
    {
        return $this->outcome;
    }

    public function getRefundReason(): ?AutoRefundReason
    {
        return $this->refundReason;
    }

    public function getRefundId(): ?string
    {
        return $this->refundId;
    }

    public function markIgnored(): static
    {
        return $this->changeOutcome(StripeEventOutcome::Ignored);
    }

    public function markApplied(): static
    {
        return $this->changeOutcome(StripeEventOutcome::Applied);
    }

    public function markRefundPending(AutoRefundReason $reason): static
    {
        $this->refundReason = $reason;

        return $this->changeOutcome(StripeEventOutcome::RefundPending);
    }

    /** Paiement sans commande de confiance : état terminal, à traiter à la main dans le tableau de bord Stripe. */
    public function markManualReview(AutoRefundReason $reason): static
    {
        $this->refundReason = $reason;

        return $this->changeOutcome(StripeEventOutcome::ManualReview);
    }

    public function getRefundStatus(): ?RefundStatus
    {
        return $this->refundStatus;
    }

    /** Remboursement confirmé par Stripe (`succeeded`) : seul état final de succès. */
    public function markRefunded(string $refundId): static
    {
        $this->refundId = $refundId;
        $this->refundStatus = RefundStatus::Succeeded;

        return $this->changeOutcome(StripeEventOutcome::Refunded);
    }

    /** Remboursement créé chez Stripe mais pas terminé (`pending` ou `requires_action`) : à réconcilier. */
    public function markRefundProcessing(string $refundId, RefundStatus $status): static
    {
        if (!$status->isInProgress()) {
            throw new \LogicException('Statut de remboursement non intermédiaire : '.$status->value);
        }
        $this->refundId = $refundId;
        $this->refundStatus = $status;

        return $this->changeOutcome(StripeEventOutcome::RefundProcessing);
    }

    /** Échec du remboursement (refus de l'API, ou remboursement `failed` / `canceled`) : intervention manuelle. */
    public function markRefundFailed(?string $refundId = null, ?RefundStatus $status = null): static
    {
        if (null !== $refundId) {
            $this->refundId = $refundId;
        }
        if (null !== $status) {
            $this->refundStatus = $status;
        }

        return $this->changeOutcome(StripeEventOutcome::RefundFailed);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function changeOutcome(StripeEventOutcome $outcome): static
    {
        $this->outcome = $outcome;
        $this->touch();

        return $this;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
