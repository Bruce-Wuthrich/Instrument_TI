<?php

declare(strict_types=1);

namespace App\Enum;

/** Critères de tri du catalogue (valeur = paramètre `sort` de l'URL). */
enum ProductSort: string
{
    case Newest = 'newest';
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';

    public function label(): string
    {
        return match ($this) {
            self::Newest => 'Nouveautés',
            self::PriceAsc => 'Prix croissant',
            self::PriceDesc => 'Prix décroissant',
        };
    }
}
