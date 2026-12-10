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
 * Traduction d'une catégorie dans une langue étrangère (en, es, nl) ; le français reste sur `Category` (ADR 0006 § 5-6).
 * Une traduction est complète (nom et slug) ou absente. Le slug est unique par langue.
 */
#[ORM\Entity]
#[ORM\Table(name: 'category_translation')]
#[ORM\UniqueConstraint(name: 'uniq_category_translation_locale', columns: ['category_id', 'locale'])]
#[ORM\UniqueConstraint(name: 'uniq_category_translation_slug', columns: ['locale', 'slug'])]
class CategoryTranslation
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Category::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Category $category;

    #[ORM\Column(type: Types::STRING, length: 5)]
    #[Assert\Choice(choices: Locales::TRANSLATED, message: 'validation.admin.translation_locale_invalid')]
    private string $locale;

    #[ORM\Column(type: Types::STRING, length: 100)]
    #[Assert\NotBlank(message: 'validation.admin.category_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.admin.name_too_long')]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 120)]
    #[Assert\NotBlank(message: 'validation.admin.slug_required')]
    #[Assert\Length(max: 120, maxMessage: 'validation.admin.slug_too_long')]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'validation.admin.slug_invalid')]
    private string $slug;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description;

    public function __construct(Category $category, string $locale, string $name, string $slug, ?string $description = null)
    {
        $this->id = new UuidV7();
        $this->category = $category;
        $this->locale = $locale;
        $this->name = $name;
        $this->slug = $slug;
        $this->description = $description;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCategory(): Category
    {
        return $this->category;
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

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }
}
