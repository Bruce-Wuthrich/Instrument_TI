<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use App\Form\Admin\Model\CategoryTranslationInput;
use App\Form\Admin\Model\ProductTranslationInput;
use App\I18n\Locales;
use Symfony\Component\Form\FormInterface;

/**
 * Applique à un produit ou une catégorie les onglets de langue soumis dans le back-office (ADR 0006 § 8).
 *
 * Tout vide : traduction retirée ; complet : créée ou mise à jour ; partiel : rien n'est appliqué (l'erreur de
 * l'objet de saisie suffit). Tout changement de produit appelle `touch()`, pour que Doctrine émette l'UPDATE
 * de `product` et vérifie la version (verrou optimiste) même quand seules les traductions ont changé.
 */
final class CatalogueTranslationSynchronizer
{
    public const string FIELD_PREFIX = 'translation_';

    /**
     * Lit les champs `translation_<langue>` du formulaire racine et les applique à l'entité du formulaire.
     *
     * @param FormInterface<mixed> $form
     */
    public function synchronizeForm(FormInterface $form): void
    {
        $entity = $form->getData();
        if (!$entity instanceof Product && !$entity instanceof Category) {
            return;
        }

        foreach (Locales::TRANSLATED as $locale) {
            $name = self::FIELD_PREFIX.$locale;
            if (!$form->has($name)) {
                continue;
            }

            $input = $form->get($name)->getData();
            if ($input instanceof ProductTranslationInput || $input instanceof CategoryTranslationInput) {
                $this->apply($entity, $locale, $input);
            }
        }
    }

    /** @return bool vrai si l'entité a été modifiée */
    public function apply(Product|Category $entity, string $locale, ProductTranslationInput|CategoryTranslationInput $input): bool
    {
        if (!\in_array($locale, Locales::TRANSLATED, true)) {
            throw new \InvalidArgumentException(sprintf('Langue non traduisible : %s.', $locale));
        }

        $changed = match (true) {
            $entity instanceof Product && $input instanceof ProductTranslationInput => $this->applyToProduct($entity, $locale, $input),
            $entity instanceof Category && $input instanceof CategoryTranslationInput => $this->applyToCategory($entity, $locale, $input),
            default => throw new \InvalidArgumentException('Objet de saisie incompatible avec l\'entité.'),
        };

        if ($changed && $entity instanceof Product) {
            $entity->touch();
        }

        return $changed;
    }

    private function applyToProduct(Product $product, string $locale, ProductTranslationInput $input): bool
    {
        $existing = $product->getTranslation($locale);

        if ($input->isEmpty()) {
            if (null === $existing) {
                return false;
            }
            $product->removeTranslation($locale);

            return true;
        }

        if (!$input->isComplete()) {
            return false;
        }

        $name = trim((string) $input->name);
        $description = trim((string) $input->description);
        $provenance = '' === trim((string) $input->provenance) ? null : trim((string) $input->provenance);

        if (null === $existing) {
            $product->addTranslation(new ProductTranslation($product, $locale, $name, $description, $provenance));

            return true;
        }

        if ($existing->getName() === $name && $existing->getDescription() === $description && $existing->getProvenance() === $provenance) {
            return false;
        }

        $existing->setName($name)->setDescription($description)->setProvenance($provenance);

        return true;
    }

    private function applyToCategory(Category $category, string $locale, CategoryTranslationInput $input): bool
    {
        $existing = $category->getTranslation($locale);

        if ($input->isEmpty()) {
            if (null === $existing) {
                return false;
            }
            $category->removeTranslation($locale);

            return true;
        }

        if (!$input->isComplete()) {
            return false;
        }

        $input->generateSlugIfMissing($locale);
        $name = trim((string) $input->name);
        $slug = trim((string) $input->slug);
        $description = '' === trim((string) $input->description) ? null : trim((string) $input->description);

        if (null === $existing) {
            $category->addTranslation(new CategoryTranslation($category, $locale, $name, $slug, $description));

            return true;
        }

        if ($existing->getName() === $name && $existing->getSlug() === $slug && $existing->getDescription() === $description) {
            return false;
        }

        $existing->setName($name)->setSlug($slug)->setDescription($description);

        return true;
    }
}
