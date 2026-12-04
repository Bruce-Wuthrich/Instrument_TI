<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Category;
use App\Repository\CategoryRepository;
use Twig\Attribute\AsTwigFunction;

/** Fournit l'arbre de catégories au menu : `nav_categories()` (une seule requête par page). */
final class NavigationExtension
{
    /** @var list<Category>|null */
    private ?array $roots = null;

    public function __construct(private readonly CategoryRepository $categories)
    {
    }

    /**
     * @return list<Category>
     */
    #[AsTwigFunction('nav_categories')]
    public function navCategories(): array
    {
        return $this->roots ??= $this->categories->findRootsWithChildren();
    }
}
