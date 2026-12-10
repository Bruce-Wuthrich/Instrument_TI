<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[ORM\Entity]
#[ORM\Table(name: 'product_image')]
#[ORM\Index(name: 'idx_product_image_position', columns: ['product_id', 'position'])]
#[Vich\Uploadable]
class ProductImage
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'images')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /** Nom du fichier seul (le fichier réside dans public/uploads/products/). */
    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $imageFilename = null;

    #[Vich\UploadableField(mapping: 'product_image', fileNameProperty: 'imageFilename')]
    #[Assert\Image(
        maxSize: '2M',
        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
        maxWidth: 6000,
        maxHeight: 6000,
        detectCorrupted: true,
        maxSizeMessage: 'validation.admin.image_too_heavy',
        mimeTypesMessage: 'validation.admin.image_mime_type',
        maxWidthMessage: 'validation.admin.image_too_wide',
        maxHeightMessage: 'validation.admin.image_too_tall',
        corruptedMessage: 'validation.admin.image_corrupted',
    )]
    private ?File $imageFile = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255, maxMessage: 'validation.admin.alt_text_too_long')]
    private ?string $altText = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    #[Assert\PositiveOrZero(message: 'validation.admin.position_not_negative')]
    #[Assert\LessThanOrEqual(value: 32767, message: 'validation.admin.position_too_high')]
    private int $position = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Product $product, int $position = 0, ?string $altText = null)
    {
        $this->id = new UuidV7();
        $this->product = $product;
        $this->position = $position;
        $this->altText = $altText;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** Un fichier doit être fourni tant qu'aucun nom de fichier n'est enregistré. */
    #[Assert\Callback]
    public function validateFilePresence(ExecutionContextInterface $context): void
    {
        if (null === $this->imageFile && null === $this->imageFilename) {
            $context->buildViolation('validation.admin.image_required')
                ->atPath('imageFile')
                ->addViolation();
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getImageFilename(): ?string
    {
        return $this->imageFilename;
    }

    public function setImageFilename(?string $imageFilename): static
    {
        $this->imageFilename = $imageFilename;

        return $this;
    }

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    /** Met à jour `updatedAt` : Vich n'enregistre le changement que si une propriété mappée varie. */
    public function setImageFile(?File $imageFile): static
    {
        $this->imageFile = $imageFile;

        if (null !== $imageFile) {
            $this->updatedAt = new \DateTimeImmutable();
        }

        return $this;
    }

    public function getAltText(): ?string
    {
        return $this->altText;
    }

    public function setAltText(?string $altText): static
    {
        $this->altText = $altText;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
