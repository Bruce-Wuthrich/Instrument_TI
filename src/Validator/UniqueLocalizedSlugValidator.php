<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/** Voir `UniqueLocalizedSlug` : compare l'état de la catégorie validée à celui de la base, pour les autres catégories. */
final class UniqueLocalizedSlugValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueLocalizedSlug) {
            throw new UnexpectedTypeException($constraint, UniqueLocalizedSlug::class);
        }

        if (!$value instanceof Category) {
            throw new UnexpectedTypeException($value, Category::class);
        }

        foreach ($value->getTranslations() as $locale => $translation) {
            $slug = $translation->getSlug();
            if ('' === $slug) {
                continue;
            }

            if ($this->countOtherCategoriesWithFrenchSlug($value, $slug) > 0) {
                $this->context->buildViolation($constraint->translatedTakenByFrenchMessage)
                    ->setParameter('{{ slug }}', $slug)
                    ->setParameter('{{ locale }}', (string) $locale)
                    ->atPath('translations['.$locale.'].slug')
                    ->addViolation();
            } elseif ($this->countOtherTranslationsWithSlug($value, $slug, (string) $locale) > 0) {
                $this->context->buildViolation($constraint->translatedTakenMessage)
                    ->setParameter('{{ slug }}', $slug)
                    ->setParameter('{{ locale }}', (string) $locale)
                    ->atPath('translations['.$locale.'].slug')
                    ->addViolation();
            }
        }

        if ('' !== $value->getSlug() && $this->countOtherTranslationsWithSlug($value, $value->getSlug(), null) > 0) {
            $this->context->buildViolation($constraint->frenchTakenByTranslationMessage)
                ->setParameter('{{ slug }}', $value->getSlug())
                ->atPath('slug')
                ->addViolation();
        }
    }

    private function countOtherCategoriesWithFrenchSlug(Category $category, string $slug): int
    {
        return (int) $this->entityManager->createQuery(
            'SELECT COUNT(c.id) FROM '.Category::class.' c WHERE c.slug = :slug AND c.id <> :id',
        )
            ->setParameter('slug', $slug)
            ->setParameter('id', $category->getId(), UuidType::NAME)
            ->getSingleScalarResult();
    }

    /** `$locale` null : toutes langues. */
    private function countOtherTranslationsWithSlug(Category $category, string $slug, ?string $locale): int
    {
        $dql = 'SELECT COUNT(t.id) FROM '.CategoryTranslation::class.' t WHERE t.slug = :slug AND IDENTITY(t.category) <> :id';
        if (null !== $locale) {
            $dql .= ' AND t.locale = :locale';
        }

        $query = $this->entityManager->createQuery($dql)
            ->setParameter('slug', $slug)
            ->setParameter('id', $category->getId(), UuidType::NAME);
        if (null !== $locale) {
            $query->setParameter('locale', $locale);
        }

        return (int) $query->getSingleScalarResult();
    }
}
