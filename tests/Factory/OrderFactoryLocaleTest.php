<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Factory\OrderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** La fabrique n'accepte que les langues du site. */
final class OrderFactoryLocaleTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    /** @return iterable<string, array{0: string}> */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr'];
        yield 'en' => ['en'];
        yield 'es' => ['es'];
        yield 'nl' => ['nl'];
    }

    #[DataProvider('langues')]
    public function testCommandeCreeeDansChaqueLangue(string $langue): void
    {
        self::assertSame($langue, OrderFactory::createOne(['locale' => $langue])->getLocale());
    }

    public function testLeFrancaisEstLaLangueParDefaut(): void
    {
        self::assertSame('fr', OrderFactory::createOne()->getLocale());
    }

    public function testUneLangueHorsListeEstRefusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non prise en charge');

        OrderFactory::createOne(['locale' => 'de']);
    }
}
