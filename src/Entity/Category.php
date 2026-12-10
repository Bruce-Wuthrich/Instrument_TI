<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CategoryRepository;
use App\Validator\CategoryDepth;
use App\Validator\UniqueLocalizedSlug;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CategoryRepository::class)]
#[ORM\Table(name: 'category')]
#[ORM\UniqueConstraint(name: 'uniq_category_slug', columns: ['slug'])]
#[UniqueEntity(fields: ['slug'], message: 'validation.admin.category_slug_taken')]
#[CategoryDepth]
#[UniqueLocalizedSlug]
class Category
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Category $parent = null;

    /** @var Collection<int, Category> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $children;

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
    private ?string $description = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    #[Assert\PositiveOrZero(message: 'validation.admin.position_not_negative')]
    #[Assert\LessThanOrEqual(value: 32767, message: 'validation.admin.position_too_high')]
    private int $position = 0;

    /**
     * Traductions (en, es, nl) indexées par langue ; le français reste sur la catégorie.
     *
     * @var Collection<string, CategoryTranslation>
     */
    #[ORM\OneToMany(targetEntity: CategoryTranslation::class, mappedBy: 'category', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EAGER', indexBy: 'locale')]
    #[Assert\Valid]
    private Collection $translations;

    /** @var Collection<int, Product> */
    #[ORM\OneToMany(targetEntity: Product::class, mappedBy: 'category')]
    private Collection $products;

    public function __construct(string $name, string $slug, ?Category $parent = null)
    {
        $this->id = new UuidV7();
        $this->name = $name;
        $this->slug = $slug;
        $this->parent = $parent;
        $this->children = new ArrayCollection();
        $this->translations = new ArrayCollection();
        $this->products = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getParent(): ?Category
    {
        return $this->parent;
    }

    public function setParent(?Category $parent): static
    {
        $this->parent = $parent;

        return $this;
    }

    /**
     * @return Collection<int, Category>
     */
    public function getChildren(): Collection
    {
        return $this->children;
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

    /**
     * @return Collection<string, CategoryTranslation>
     */
    public function getTranslations(): Collection
    {
        return $this->translations;
    }

    public function getTranslation(string $locale): ?CategoryTranslation
    {
        return $this->translations->get($locale);
    }

    /** Ajoute ou remplace la traduction de sa langue. */
    public function addTranslation(CategoryTranslation $translation): static
    {
        $this->translations->set($translation->getLocale(), $translation);

        return $this;
    }

    public function removeTranslation(string $locale): static
    {
        $this->translations->remove($locale);

        return $this;
    }

    /** Nom dans la langue demandée ; repli sur le français. */
    public function getLocalizedName(string $locale): string
    {
        $translation = $this->translations->get($locale);

        return null !== $translation && '' !== trim($translation->getName()) ? $translation->getName() : $this->name;
    }

    /** Slug dans la langue demandée ; le slug français sert de repli (et de slug canonique sans traduction). */
    public function getLocalizedSlug(string $locale): string
    {
        $translation = $this->translations->get($locale);

        return null !== $translation && '' !== $translation->getSlug() ? $translation->getSlug() : $this->slug;
    }

    /** Description dans la langue demandée ; repli sur le français. */
    public function getLocalizedDescription(string $locale): ?string
    {
        $description = $this->translations->get($locale)?->getDescription();

        return null !== $description && '' !== trim($description) ? $description : $this->description;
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

    /**
     * @return Collection<int, Product>
     */
    public function getProducts(): Collection
    {
        return $this->products;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
