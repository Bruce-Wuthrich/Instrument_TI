<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\I18n\Locales;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Résout le slug d'une URL `/{langue}/catalogue/{slug}` en catégorie (ADR 0006 § 6).
 *
 * - `fr` : slug français, canonique.
 * - autre langue : slug traduit (canonique) ; à défaut slug français, qui est alors soit à rediriger
 *   (la catégorie a une traduction dans cette langue), soit canonique (repli : pas de traduction) ;
 * - sinon `null` (404) : le slug d'une autre langue étrangère n'est pas redirigé.
 */
final class CategorySlugResolver
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function resolve(string $slug, string $locale): ?CategorySlugMatch
    {
        if (\in_array($locale, Locales::TRANSLATED, true)) {
            $translation = $this->entityManager->getRepository(CategoryTranslation::class)->findOneBy(['locale' => $locale, 'slug' => $slug]);
            if (null !== $translation) {
                return new CategorySlugMatch($translation->getCategory(), true);
            }
        }

        $category = $this->entityManager->getRepository(Category::class)->findOneBy(['slug' => $slug]);
        if (null === $category) {
            return null;
        }

        // Une traduction dans la langue existe : son slug est l'URL canonique, celle-ci est une ancienne forme.
        return new CategorySlugMatch($category, null === $category->getTranslation($locale));
    }
}
