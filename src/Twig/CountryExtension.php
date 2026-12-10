<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\Intl\Countries;
use Twig\Attribute\AsTwigFilter;

/** Filtre Twig `country_label` : nom d'un code pays ISO dans la langue courante (`{{ 'FR'|country_label }}`). */
final class CountryExtension
{
    #[AsTwigFilter('country_label')]
    public function label(string $code): string
    {
        return Countries::exists($code) ? Countries::getName($code) : $code;
    }
}
