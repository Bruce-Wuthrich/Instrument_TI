<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Payment\Stripe\StripeInstance;
use PHPUnit\Framework\TestCase;

/** Identifiant d'instance posé en métadonnée Stripe (ADR 0010, révision 1, P1). */
final class StripeInstanceTest extends TestCase
{
    public function testLaVariableRenseigneeEstUtilisee(): void
    {
        self::assertSame('dev-poste-1', (new StripeInstance('dev-poste-1', 'http://localhost:8000'))->id());
    }

    public function testLaValeurEstNettoyeeEtBornee(): void
    {
        $id = (new StripeInstance(" poste <1>\n".str_repeat('x', 100), 'http://localhost:8000'))->id();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9._-]{1,40}$/', $id);
    }

    public function testSansVariableUnHachageCourtDeDefaultUriEstUtilise(): void
    {
        $a = (new StripeInstance(null, 'http://localhost:8000'))->id();
        $b = (new StripeInstance('', 'http://localhost:8000/'))->id();
        $autre = (new StripeInstance(null, 'https://preprod.example.test'))->id();

        self::assertMatchesRegularExpression('/^u-[0-9a-f]{12}$/', $a);
        self::assertSame($a, $b, 'Casse et barre finale sans effet ; variable vide = absente.');
        self::assertNotSame($a, $autre, 'Deux URL publiques différentes donnent deux instances différentes.');
    }

    public function testLeConteneurDeTestUtiliseLaVariableDeEnvTest(): void
    {
        self::assertSame('instance-de-test', (new StripeInstance($_SERVER['APP_STRIPE_INSTANCE'] ?? null, 'http://localhost'))->id());
    }
}
