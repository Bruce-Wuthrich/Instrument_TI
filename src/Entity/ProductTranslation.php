<?php

declare(strict_types=1);

namespace App\Entity;

use App\I18n\Locales;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Traduction d'un produit dans une langue étrangère (en, es, nl) ; le français reste sur `Product` (ADR 0006 § 5).
 * Une traduction est complète (nom et description) ou absente.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_translation')]
#[ORM\UniqueConstraint(name: 'uniq_product_translation_locale', columns: ['product_id', 'locale'])]
class ProductTranslation
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\Column(type: Types::STRING, length: 5)]
    #[Assert\Choice(choices: Locales::TRANSLATED, message: 'validation.admin.translation_locale_invalid')]
    private string $locale;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Assert\NotBlank(message: 'validation.admin.translation_name_required')]
    #[Assert\Length(max: 255, maxMessage: 'validation.admin.name_too_long')]
    private string $name;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'validation.admin.translation_description_required')]
    private string $description;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255, maxMessage: 'validation.admin.provenance_too_long')]
    private ?string $provenance;

    public function __construct(Product $product, string $locale, string $name, string $description, ?string $provenance = null)
    {
        $this->id = new UuidV7();
        $this->product = $product;
        $this->locale = $locale;
        $this->name = $name;
        $this->description = $description;
        $this->provenance = $provenance;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getLocale(): string
    {
        return $this->locale;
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

    public function getProvenance(): ?string
    {
        return $this->provenance;
    }

    public function setProvenance(?string $provenance): static
    {
        $this->provenance = $provenance;

        return $this;
    }
}
