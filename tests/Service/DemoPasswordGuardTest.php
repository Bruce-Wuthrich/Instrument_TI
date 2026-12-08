<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\DemoPasswordGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemoPasswordGuardTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool, bool}> environnement, mot de passe, strict, autorisé */
    public static function cas(): iterable
    {
        yield 'prod refusé même avec un mot de passe fort' => ['prod', 'un-mot-de-passe-tres-solide', false, false];
        yield 'dev avec password autorisé' => ['dev', 'password', false, true];
        yield 'test avec password autorisé' => ['test', 'password', false, true];
        yield 'dev strict avec password refusé' => ['dev', 'password', true, false];
        yield 'dev strict avec mot de passe court refusé' => ['dev', 'court-11-c', true, false];
        yield 'dev strict avec mot de passe fort autorisé' => ['dev', 'un-mot-de-passe-tres-solide', true, true];
        yield 'préprod hors dev/test avec password refusé' => ['preprod', 'password', false, false];
        yield 'préprod hors dev/test avec 11 caractères refusé' => ['preprod', '12345678901', false, false];
        yield 'préprod hors dev/test avec 12 caractères autorisé' => ['preprod', '123456789012', false, true];
    }

    #[DataProvider('cas')]
    public function testRegles(string $env, string $motDePasse, bool $strict, bool $autorise): void
    {
        $garde = new DemoPasswordGuard($env, $motDePasse, $strict);

        if (!$autorise) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/refusé/');
        }
        $garde->assertAllowed();
        if ($autorise) {
            self::assertSame($motDePasse, $garde->password());
        }
    }
}
