<?php

declare(strict_types=1);

namespace App\Tests\I18n;

use App\I18n\CurrentLocale;
use App\I18n\Locales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** La langue vient de la requête, bornée à la liste du site, `fr` en repli. */
final class CurrentLocaleTest extends TestCase
{
    /** @return iterable<string, array{0: ?string, 1: string}> */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr', 'fr'];
        yield 'en' => ['en', 'en'];
        yield 'es' => ['es', 'es'];
        yield 'nl' => ['nl', 'nl'];
        yield 'inconnue' => ['de', 'fr'];
        yield 'régionale' => ['en_GB', 'fr'];
        yield 'vide' => ['', 'fr'];
        yield 'absente' => [null, 'fr'];
    }

    #[DataProvider('langues')]
    public function testNormalisation(?string $entree, string $attendue): void
    {
        self::assertSame($attendue, Locales::normalize($entree));
    }

    #[DataProvider('langues')]
    public function testLangueDeLaRequeteCourante(?string $entree, string $attendue): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $request->setLocale($entree ?? 'fr');
        $stack->push($request);

        self::assertSame($attendue, (new CurrentLocale($stack))->get());
    }

    public function testHorsRequeteLeFrancaisEstUtilise(): void
    {
        self::assertSame('fr', (new CurrentLocale(new RequestStack()))->get());
    }

    public function testUnParametreDeRequeteNEstJamaisLu(): void
    {
        $stack = new RequestStack();
        $request = Request::create('/panier', 'GET', ['_locale' => 'es', 'locale' => 'es']);
        $request->setDefaultLocale('fr');
        $stack->push($request);

        self::assertSame('fr', (new CurrentLocale($stack))->get());
    }
}
