<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Payment\Stripe\InvalidStripeSignatureException;
use App\Payment\Stripe\StripeConfigurationException;
use App\Payment\Stripe\StripePhpApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\Util\ApiVersion;

/** Contrôles de configuration et de signature du SDK encapsulé : aucun appel réseau. */
final class StripePhpApiTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function clesRefusees(): iterable
    {
        yield 'clé vide' => [''];
        yield 'clé factice' => ['sk_test_FAUX_a_remplacer_dans_env_local'];
        yield 'clé de production' => ['sk_live_abcdefghijklmnop'];
        yield 'clé restreinte de production' => ['rk_live_abcdefghijklmnop'];
        yield 'format inconnu' => ['pk_test_abcdefghijklmnop'];
    }

    #[DataProvider('clesRefusees')]
    public function testCleRefuseeAvantToutAppelReseau(string $cle): void
    {
        $this->expectException(StripeConfigurationException::class);

        (new StripePhpApi($cle))->expireCheckoutSession('cs_test_1');
    }

    public function testLeMessageDeCleVideIndiqueOuLaRenseigner(): void
    {
        $this->expectExceptionMessage('Renseignez STRIPE_SECRET_KEY dans .env.local');

        (new StripePhpApi(''))->expireCheckoutSession('cs_test_1');
    }

    public function testLaVersionDApiEstEpingleeSurCelleDuSdk(): void
    {
        self::assertSame(\constant(ApiVersion::class.'::CURRENT'), StripePhpApi::API_VERSION, 'Une montée de version du SDK doit être une décision explicite.');
    }

    public function testSignatureValideAccepteeSansReseau(): void
    {
        $secret = 'whsec_test_secret';
        $payload = json_encode([
            'id' => 'evt_test_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => 1_700_000_000,
            'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session']],
        ], \JSON_THROW_ON_ERROR);
        $t = time();
        $header = sprintf('t=%d,v1=%s', $t, hash_hmac('sha256', $t.'.'.$payload, $secret));

        $event = (new StripePhpApi(''))->verifyWebhookEvent($payload, $header, $secret);

        self::assertSame('evt_test_1', $event->id);
        self::assertSame('checkout.session.completed', $event->type);
        self::assertFalse($event->livemode);
        self::assertSame('cs_test_1', $event->object['id']);
    }

    public function testSignatureFausseRefusee(): void
    {
        $this->expectException(InvalidStripeSignatureException::class);

        (new StripePhpApi(''))->verifyWebhookEvent('{"id":"evt_1"}', sprintf('t=%d,v1=%s', time(), str_repeat('0', 64)), 'whsec_test_secret');
    }
}
