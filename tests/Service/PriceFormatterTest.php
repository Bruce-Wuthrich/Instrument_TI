<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PriceFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function montants(): iterable
    {
        yield 'zéro' => [0, "0,00\u{A0}€"];
        yield 'centimes seuls' => [5, "0,05\u{A0}€"];
        yield 'prix courant' => [1999, "19,99\u{A0}€"];
        yield 'milliers' => [4_850_000, "48\u{202F}500,00\u{A0}€"];
        yield 'négatif' => [-250, "-2,50\u{A0}€"];
    }

    #[DataProvider('montants')]
    public function testFormatEnEuros(int $cents, string $attendu): void
    {
        self::assertSame($attendu, (new PriceFormatter())->format($cents));
    }
}
