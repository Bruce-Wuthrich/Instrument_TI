<?php

declare(strict_types=1);

namespace App\Twig;

use App\I18n\AlternateUrlGenerator;
use App\I18n\Locales;
use Symfony\Component\Intl\Languages;
use Twig\Attribute\AsTwigFunction;

/** Sélecteur de langue : URL de la page courante dans une autre langue, langues disponibles. */
final class LocaleSwitchExtension
{
    public function __construct(private readonly AlternateUrlGenerator $alternates)
    {
    }

    #[AsTwigFunction('locale_switch_url')]
    public function switchUrl(string $locale, bool $withQuery = true): string
    {
        return $this->alternates->generate($locale, $withQuery);
    }

    /**
     * @return list<string>
     */
    #[AsTwigFunction('supported_locales')]
    public function supportedLocales(): array
    {
        return Locales::SUPPORTED;
    }

    /** Nom d'une langue dans sa propre langue (« English », « Español »…). */
    #[AsTwigFunction('locale_name')]
    public function localeName(string $locale): string
    {
        return ucfirst(Languages::getName($locale, $locale));
    }
}
