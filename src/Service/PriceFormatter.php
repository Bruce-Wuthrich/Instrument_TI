<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Formate un montant en centimes (`int`) en euros, au format français (ex. « 4 850 000,00 € »).
 *
 * Calcul volontairement 100 % entier (intdiv / modulo) : aucun `float` n'intervient, donc aucun
 * risque d'erreur d'arrondi, contrairement à `NumberFormatter` qui exigerait de diviser par 100.
 */
final class PriceFormatter
{
    private const THOUSANDS_SEPARATOR = "\u{202F}"; // espace fine insécable
    private const UNIT_SEPARATOR = "\u{00A0}"; // espace insécable avant le symbole

    public function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        $euros = number_format(intdiv($abs, 100), 0, '', self::THOUSANDS_SEPARATOR);
        $reste = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return $sign.$euros.','.$reste.self::UNIT_SEPARATOR.'€';
    }
}
