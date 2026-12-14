<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Embeddable\PostalAddress;
use App\Enum\OrderStatus;
use App\I18n\Locales;
use App\Payment\PaymentProvider;
use App\Payment\RefundStatus;
use App\Repository\OrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Commande. Son statut n'est modifié que par le workflow `order_process` (étape 9) :
 * aucun setter public de statut.
 */
#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'orders')]
#[ORM\Index(name: 'idx_orders_status', columns: ['status'])]
#[ORM\UniqueConstraint(name: 'uniq_orders_payment_reference', columns: ['payment_reference'])]
#[ORM\UniqueConstraint(name: 'uniq_orders_stripe_checkout_session_id', columns: ['stripe_checkout_session_id'])]
class Order
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $customer;

    #[ORM\Column(type: Types::STRING, length: 20, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Cart;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    #[Assert\Count(min: 1, minMessage: 'validation.order_lines_required')]
    private Collection $items;

    /** Total TTC en centimes, = somme des lignes ; figé une fois la commande créée. */
    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\PositiveOrZero(message: 'validation.order_total_negative')]
    private int $totalInCents = 0;

    #[ORM\Column(type: Types::STRING, length: 3, options: ['fixed' => true])]
    private string $currency = 'EUR';

    #[ORM\Embedded(class: PostalAddress::class, columnPrefix: 'shipping_')]
    #[Assert\Valid]
    private PostalAddress $shippingAddress;

    #[ORM\Embedded(class: PostalAddress::class, columnPrefix: 'billing_')]
    #[Assert\Valid]
    private PostalAddress $billingAddress;

    /** Langue de la commande (langue du client à la commande) : nom des lignes archivé et email dans cette langue. */
    #[ORM\Column(type: Types::STRING, length: 5, options: ['default' => Locales::DEFAULT])]
    private string $locale;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $paymentReference = null;

    /** Passerelle qui a encaissé le paiement (ADR 0010) ; nulle tant que la commande n'est pas payée. */
    #[ORM\Column(type: Types::STRING, length: 20, nullable: true, enumType: PaymentProvider::class)]
    private ?PaymentProvider $paymentProvider = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $stripeCheckoutSessionId = null;

    /** URL de la session Checkout attachée, réutilisée tant qu'elle reste valide (démarrages concurrents). */
    #[ORM\Column(type: Types::STRING, length: 2048, nullable: true)]
    private ?string $stripeCheckoutUrl = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $stripeCheckoutExpiresAt = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $refundReference = null;

    /** Statut du remboursement chez la passerelle ; `pending` / `requires_action` : en cours, la commande reste payée. */
    #[ORM\Column(type: Types::STRING, length: 20, nullable: true, enumType: RefundStatus::class)]
    private ?RefundStatus $refundStatus = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    public function __construct(User $customer, PostalAddress $shippingAddress, PostalAddress $billingAddress, string $locale = Locales::DEFAULT)
    {
        if (!\in_array($locale, Locales::SUPPORTED, true)) {
            throw new \InvalidArgumentException(sprintf('Langue non prise en charge : %s.', $locale));
        }

        $this->id = new UuidV7();
        $this->customer = $customer;
        $this->shippingAddress = $shippingAddress;
        $this->billingAddress = $billingAddress;
        $this->locale = $locale;
        $this->items = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCustomer(): User
    {
        return $this->customer;
    }

    /** Lecture seule : les transitions passent par le workflow `order_process`. */
    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    /**
     * Ajoute une ligne et recalcule le total (usage : constitution de la commande).
     */
    public function addItem(OrderItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $this->totalInCents += $item->getLineTotalInCents();
        }

        return $this;
    }

    public function getTotalInCents(): int
    {
        return $this->totalInCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getShippingAddress(): PostalAddress
    {
        return $this->shippingAddress;
    }

    public function getBillingAddress(): PostalAddress
    {
        return $this->billingAddress;
    }

    /** Fixée à la création, sans setter. */
    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getPaymentReference(): ?string
    {
        return $this->paymentReference;
    }

    public function getPaymentProvider(): ?PaymentProvider
    {
        return $this->paymentProvider;
    }

    public function getStripeCheckoutSessionId(): ?string
    {
        return $this->stripeCheckoutSessionId;
    }

    public function getStripeCheckoutUrl(): ?string
    {
        return $this->stripeCheckoutUrl;
    }

    public function getStripeCheckoutExpiresAt(): ?\DateTimeImmutable
    {
        return $this->stripeCheckoutExpiresAt;
    }

    /**
     * URL de la session Checkout attachée si elle reste valide au moins `$minRemainingSeconds` après `$now`
     * (commande toujours à payer), sinon null.
     */
    public function reusableStripeCheckoutUrl(\DateTimeImmutable $now, int $minRemainingSeconds): ?string
    {
        if (OrderStatus::PendingPayment !== $this->status || null === $this->stripeCheckoutSessionId
            || null === $this->stripeCheckoutUrl || null === $this->stripeCheckoutExpiresAt) {
            return null;
        }

        return $this->stripeCheckoutExpiresAt->getTimestamp() - $now->getTimestamp() >= $minRemainingSeconds ? $this->stripeCheckoutUrl : null;
    }

    public function getRefundReference(): ?string
    {
        return $this->refundReference;
    }

    public function getRefundStatus(): ?RefundStatus
    {
        return $this->refundStatus;
    }

    /**
     * Enregistre le paiement encaissé (appelé juste avant la transition `pay`). Ne touche pas au statut.
     * Avec Stripe, `$reference` est l'identifiant de l'intention de paiement (`pi_…`).
     */
    public function recordPayment(PaymentProvider $provider, string $reference, ?string $stripeCheckoutSessionId = null): static
    {
        $this->paymentProvider = $provider;
        $this->paymentReference = $reference;
        if (null !== $stripeCheckoutSessionId) {
            $this->stripeCheckoutSessionId = $stripeCheckoutSessionId;
        }
        // Plus aucune session à réutiliser une fois la commande payée.
        $this->stripeCheckoutUrl = null;
        $this->stripeCheckoutExpiresAt = null;

        return $this;
    }

    /** Mémorise la session Stripe Checkout faisant autorité pour la commande (son URL est réutilisée tant qu'elle est valide). */
    public function attachStripeCheckoutSession(string $sessionId, ?string $url = null, ?\DateTimeImmutable $expiresAt = null): static
    {
        $this->stripeCheckoutSessionId = $sessionId;
        $this->stripeCheckoutUrl = $url;
        $this->stripeCheckoutExpiresAt = $expiresAt;

        return $this;
    }

    /**
     * Enregistre la référence et le statut du remboursement. Ne touche pas au statut de la commande : la transition
     * `refund` n'est appliquée qu'avec `succeeded`.
     */
    public function recordRefund(string $reference, RefundStatus $status = RefundStatus::Succeeded): static
    {
        $this->refundReference = $reference;
        $this->refundStatus = $status;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** À appeler à chaque transition du workflow. */
    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    /** Renseigné par le subscriber de la transition `pay`. */
    public function markPaidAt(\DateTimeImmutable $paidAt): static
    {
        $this->paidAt = $paidAt;

        return $this;
    }
}
