<?php

declare(strict_types=1);

namespace App\Service;

use App\I18n\Locales;

/**
 * Formate un montant en centimes (`int`) en euros, au format de la langue demandée
 * (fr : « 4 850 000,00 € », en : « €4,850,000.00 », es : « 4.850.000,00 € », nl : « € 4.850.000,00 »).
 *
 * Calcul volontairement 100 % entier (intdiv / modulo) : aucun `float` n'intervient, donc aucun
 * risque d'erreur d'arrondi, contrairement à `NumberFormatter` ou `format_currency` qui exigeraient
 * de diviser par 100 (interdits ici, ADR 0006).
 */
final class PriceFormatter
{
    /**
     * Format de chaque langue : séparateur des milliers, séparateur décimal, symbole avant (`prefix`) ou après (`suffix`) le montant.
     *
     * @var array<string, array{thousands: string, decimal: string, prefix: string, suffix: string}>
     */
    private const array FORMATS = [
        'fr' => ['thousands' => "\u{202F}", 'decimal' => ',', 'prefix' => '', 'suffix' => "\u{00A0}€"],
        'en' => ['thousands' => ',', 'decimal' => '.', 'prefix' => '€', 'suffix' => ''],
        'es' => ['thousands' => '.', 'decimal' => ',', 'prefix' => '', 'suffix' => "\u{00A0}€"],
        'nl' => ['thousands' => '.', 'decimal' => ',', 'prefix' => "€\u{00A0}", 'suffix' => ''],
    ];

    /** @param string|null $locale langue du format ; `null` : français (langue de référence) */
    public function format(int $cents, ?string $locale = null): string
    {
        $format = self::FORMATS[$locale ?? Locales::DEFAULT] ?? self::FORMATS[Locales::DEFAULT];

        $abs = abs($cents);
        $euros = number_format(intdiv($abs, 100), 0, '', $format['thousands']);
        $reste = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        $sign = $cents < 0 ? '-' : '';

        return $sign.$format['prefix'].$euros.$format['decimal'].$reste.$format['suffix'];
    }
}
