<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Embeddable\PostalAddress;
use App\Enum\OrderStatus;
use App\I18n\Locales;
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

    public function setPaymentReference(?string $paymentReference): static
    {
        $this->paymentReference = $paymentReference;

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
