<?php

declare(strict_types=1);

namespace App\Enum;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Critères de tri du catalogue (valeur = paramètre `sort` de l'URL). */
enum ProductSort: string implements TranslatableInterface
{
    case Newest = 'newest';
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';

    /** Libellé traduit (`catalogue.sort.<valeur>`). */
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('catalogue.sort.'.$this->value, [], 'messages', $locale);
    }
}
