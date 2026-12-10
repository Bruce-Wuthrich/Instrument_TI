<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\I18n\Locales;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Contenu du catalogue dans la langue courante (ADR 0006 § 5) : `{{ product|localized_name }}`.
 * La langue est lue sur `LocaleSwitcher` (page, requête Live ou email) ; repli sur le français.
 */
final class CatalogueTranslationExtension
{
    public function __construct(
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[AsTwigFilter('localized_name')]
    public function name(Product|Category $entity): string
    {
        return $entity->getLocalizedName($this->localeSwitcher->getLocale());
    }

    #[AsTwigFilter('localized_description')]
    public function description(Product|Category $entity): ?string
    {
        return $entity->getLocalizedDescription($this->localeSwitcher->getLocale());
    }

    #[AsTwigFilter('localized_provenance')]
    public function provenance(Product $product): ?string
    {
        return $product->getLocalizedProvenance($this->localeSwitcher->getLocale());
    }

    #[AsTwigFilter('localized_slug')]
    public function slug(Category $category): string
    {
        return $category->getLocalizedSlug($this->localeSwitcher->getLocale());
    }

    /**
     * Texte alternatif d'une image : en français, le texte saisi s'il existe ; dans les autres langues
     * (le texte saisi est en français seulement), phrase construite à partir du nom traduit.
     */
    #[AsTwigFunction('product_image_alt')]
    public function imageAlt(?ProductImage $image, Product $product): string
    {
        $locale = $this->localeSwitcher->getLocale();
        $name = $product->getLocalizedName($locale);

        if (Locales::DEFAULT === $locale) {
            $saisi = $image?->getAltText();
            if (null !== $saisi && '' !== $saisi) {
                return $saisi;
            }
        }

        return $this->translator->trans('product.image_alt', ['name' => $name], null, $locale);
    }
}
