<?php

declare(strict_types=1);

namespace App\I18n;

use App\Service\PriceFormatter;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Montant en centimes (`int`) formaté par `PriceFormatter` au moment de la traduction du message qui le porte,
 * dans la langue d'affichage (utilisable comme paramètre de `TranslatableMessage`).
 */
final class TranslatablePrice implements TranslatableInterface
{
    public function __construct(
        private readonly int $cents,
        private readonly PriceFormatter $formatter,
    ) {
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $this->formatter->format($this->cents, $locale ?? $translator->getLocale());
    }
}
