<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\PriceFormatter;
use Twig\Attribute\AsTwigFilter;

/** Filtre Twig `price` : `{{ product.priceInCents|price }}`. */
final class PriceExtension
{
    public function __construct(private readonly PriceFormatter $formatter)
    {
    }

    #[AsTwigFilter('price')]
    public function price(int $cents): string
    {
        return $this->formatter->format($cents);
    }
}
