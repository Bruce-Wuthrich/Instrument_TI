<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\PriceFormatter;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Attribute\AsTwigFilter;

/** Filtre Twig `price` : `{{ product.priceInCents|price }}`, au format de la langue courante. */
final class PriceExtension
{
    public function __construct(
        private readonly PriceFormatter $formatter,
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[AsTwigFilter('price')]
    public function price(int $cents): string
    {
        return $this->formatter->format($cents, $this->localeSwitcher->getLocale());
    }
}
