<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ligne de commande : archive immuable (snapshot du produit à l'achat).
 * Aucun setter ; aucune mise à jour SQL (readOnly).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'order_item')]
class OrderItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private readonly Uuid $id;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private readonly Order $order;

    /** Référence conservée pour le stock et « racheter » ; null si le produit est supprimé. */
    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private readonly ?Product $product;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private readonly string $productName;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private readonly ?string $productImage;

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\Positive(message: 'validation.order_item_price_positive')]
    private readonly int $unitPriceInCents;

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\Positive(message: 'validation.order_item_quantity_positive')]
    private readonly int $quantity;

    public function __construct(
        Order $order,
        ?Product $product,
        string $productName,
        ?string $productImage,
        int $unitPriceInCents,
        int $quantity,
    ) {
        $this->id = new UuidV7();
        $this->order = $order;
        $this->product = $product;
        $this->productName = $productName;
        $this->productImage = $productImage;
        $this->unitPriceInCents = $unitPriceInCents;
        $this->quantity = $quantity;
    }

    /**
     * Crée la ligne en copiant le nom (dans la langue de la commande) et le prix du produit, puis l'ajoute à la commande.
     *
     * `$productImage` est le nom de la copie archivée de l'image principale (dossier des commandes,
     * voir `OrderImageArchiver`), null si le produit n'a pas d'image : jamais le fichier du catalogue.
     */
    public static function snapshotOf(Order $order, Product $product, int $quantity, ?string $productImage): self
    {
        $item = new self(
            $order,
            $product,
            $product->getLocalizedName($order->getLocale()),
            $productImage,
            $product->getPriceInCents(),
            $quantity,
        );
        $order->addItem($item);

        return $item;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function getProductName(): string
    {
        return $this->productName;
    }

    public function getProductImage(): ?string
    {
        return $this->productImage;
    }

    public function getUnitPriceInCents(): int
    {
        return $this->unitPriceInCents;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getLineTotalInCents(): int
    {
        return $this->unitPriceInCents * $this->quantity;
    }
}
