<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProductRepository;
use App\Validator\LeafCategory;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table(name: 'product')]
#[ORM\Index(name: 'idx_product_published', columns: ['is_published'])]
#[ORM\Index(name: 'idx_product_rare', columns: ['is_rare'])]
class Product
{
    /** Prix unitaire maximal : 5 000 000 € (colonne INT, plafond volontairement bas). */
    public const MAX_PRICE_IN_CENTS = 500_000_000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Category::class, inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: 'La catégorie est obligatoire.')]
    #[LeafCategory]
    private ?Category $category;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Assert\NotBlank(message: 'Le nom du produit est obligatoire.')]
    #[Assert\Length(max: 255, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    private string $name;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'La description est obligatoire.')]
    private string $description;

    /** Prix TTC en centimes. */
    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\Positive(message: 'Le prix doit être strictement positif.')]
    #[Assert\LessThanOrEqual(value: self::MAX_PRICE_IN_CENTS, message: 'Le prix ne peut pas dépasser 5 000 000 €.')]
    private int $priceInCents;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Assert\PositiveOrZero(message: 'Le stock ne peut pas être négatif.')]
    #[Assert\LessThanOrEqual(value: 1_000_000, message: 'Le stock ne peut pas dépasser {{ compared_value }}.')]
    private int $stock = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $isPublished = true;

    /** @var Collection<int, ProductImage> */
    #[ORM\OneToMany(targetEntity: ProductImage::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    #[Assert\Count(max: 10, maxMessage: 'Un produit ne peut pas avoir plus de {{ limit }} images.')]
    #[Assert\Valid]
    private Collection $images;

    /** Luthier, atelier ou marque. */
    #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
    #[Assert\Length(max: 150, maxMessage: 'Le luthier ne peut pas dépasser {{ limit }} caractères.')]
    private ?string $makerName = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $yearMade = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255, maxMessage: 'La provenance ne peut pas dépasser {{ limit }} caractères.')]
    private ?string $provenance = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $hasCertificate = false;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isRare = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * Verrou optimiste (audit étape 10, M4) : incrémenté par Doctrine à chaque UPDATE du produit
     * (stock décrémenté par un paiement, modification dans le back-office).
     */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name, string $description, int $priceInCents, ?Category $category, int $stock = 0)
    {
        $this->id = new UuidV7();
        $this->name = $name;
        $this->description = $description;
        $this->priceInCents = $priceInCents;
        $this->category = $category;
        $this->stock = $stock;
        $this->images = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    /**
     * Produit vierge pour le formulaire de création du back-office : la catégorie (obligatoire,
     * validée par `NotNull`) est choisie dans le formulaire.
     */
    public static function blank(): self
    {
        return new self('', '', 0, null);
    }

    #[Assert\Callback]
    public function validateYearMade(ExecutionContextInterface $context): void
    {
        if (null === $this->yearMade) {
            return;
        }

        $maxYear = (int) new \DateTimeImmutable()->format('Y');
        if ($this->yearMade < 1500 || $this->yearMade > $maxYear) {
            $context->buildViolation('L\'année de fabrication doit être comprise entre 1500 et {{ max }}.')
                ->setParameter('{{ max }}', (string) $maxYear)
                ->atPath('yearMade')
                ->addViolation();
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPriceInCents(): int
    {
        return $this->priceInCents;
    }

    public function setPriceInCents(int $priceInCents): static
    {
        $this->priceInCents = $priceInCents;

        return $this;
    }

    public function getStock(): int
    {
        return $this->stock;
    }

    /** Décrémente le stock à l'encaissement d'une commande ; refuse de passer sous zéro. */
    public function decreaseStock(int $quantity): static
    {
        if ($quantity < 1 || $quantity > $this->stock) {
            throw new \DomainException(sprintf('Impossible de retirer %d exemplaire(s) : stock disponible %d.', $quantity, $this->stock));
        }
        $this->stock -= $quantity;

        return $this;
    }

    public function setStock(int $stock): static
    {
        $this->stock = $stock;

        return $this;
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }

    public function setIsPublished(bool $isPublished): static
    {
        $this->isPublished = $isPublished;

        return $this;
    }

    /**
     * @return Collection<int, ProductImage>
     */
    public function getImages(): Collection
    {
        return $this->images;
    }

    public function addImage(ProductImage $image): static
    {
        if (!$this->images->contains($image)) {
            $this->images->add($image);
        }

        return $this;
    }

    public function removeImage(ProductImage $image): static
    {
        $this->images->removeElement($image);

        return $this;
    }

    /**
     * Image principale : celle dont la position est la plus basse.
     */
    public function getMainImage(): ?ProductImage
    {
        $main = null;
        foreach ($this->images as $image) {
            if (null === $main || $image->getPosition() < $main->getPosition()) {
                $main = $image;
            }
        }

        return $main;
    }

    public function getMakerName(): ?string
    {
        return $this->makerName;
    }

    public function setMakerName(?string $makerName): static
    {
        $this->makerName = $makerName;

        return $this;
    }

    public function getYearMade(): ?int
    {
        return $this->yearMade;
    }

    public function setYearMade(?int $yearMade): static
    {
        $this->yearMade = $yearMade;

        return $this;
    }

    public function getProvenance(): ?string
    {
        return $this->provenance;
    }

    public function setProvenance(?string $provenance): static
    {
        $this->provenance = $provenance;

        return $this;
    }

    public function hasCertificate(): bool
    {
        return $this->hasCertificate;
    }

    public function setHasCertificate(bool $hasCertificate): static
    {
        $this->hasCertificate = $hasCertificate;

        return $this;
    }

    public function isRare(): bool
    {
        return $this->isRare;
    }

    public function setIsRare(bool $isRare): static
    {
        $this->isRare = $isRare;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** À appeler à chaque modification du produit. */
    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
