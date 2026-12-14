<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Payment\Stripe\StripePhpApi;
use App\Webhook\StripeRequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/** Lecteur du webhook Stripe (ADR 0010 §7) : aucune requête réseau, signature calculée localement. */
final class StripeRequestParserTest extends TestCase
{
    private const SECRET_FAUX_POUR_TEST = 'whsec_FAUX_a_remplacer_dans_env_local';
    private const SECRET = 'whsec_cle_de_test_locale_sans_valeur';

    private function parser(): StripeRequestParser
    {
        return new StripeRequestParser(new StripePhpApi(''), new NullLogger());
    }

    private function sign(string $payload, ?int $time = null, string $secret = self::SECRET): string
    {
        $time ??= time();

        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret);
    }

    private function request(string $payload, ?string $signature, string $method = 'POST'): Request
    {
        $request = Request::create('/webhook/stripe', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload);
        if (null !== $signature) {
            $request->headers->set('Stripe-Signature', $signature);
        }

        return $request;
    }

    private function completedPayload(): string
    {
        return (string) json_encode([
            'id' => 'evt_test_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => 1_800_000_000,
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'amount_total' => 129900,
                'currency' => 'eur',
                'client_reference_id' => '0192f5c0-0000-7000-8000-000000000001',
                'metadata' => ['order_id' => '0192f5c0-0000-7000-8000-000000000001', 'app_instance' => 'instance-de-test'],
                'payment_intent' => 'pi_test_1',
                'customer_email' => 'client@example.test',
                'customer_details' => ['email' => 'client@example.test', 'name' => 'Client Test', 'address' => ['city' => 'Paris']],
            ]],
        ]);
    }

    public function testSignatureValideDonneUnEvenementAChargeUtileReduite(): void
    {
        $payload = $this->completedPayload();

        $event = $this->parser()->parse($this->request($payload, $this->sign($payload)), self::SECRET);

        self::assertNotNull($event);
        self::assertInstanceOf(\Symfony\Component\RemoteEvent\RemoteEvent::class, $event);
        self::assertSame('checkout.session.completed', $event->getName());
        self::assertSame('evt_test_1', $event->getId());
        self::assertSame([
            'livemode' => false,
            'created' => 1_800_000_000,
            'session_id' => 'cs_test_1',
            'mode' => 'payment',
            'payment_status' => 'paid',
            'amount_total' => 129900,
            'currency' => 'eur',
            'client_reference_id' => '0192f5c0-0000-7000-8000-000000000001',
            'metadata_order_id' => '0192f5c0-0000-7000-8000-000000000001',
            'metadata_instance' => 'instance-de-test',
            'payment_intent' => 'pi_test_1',
        ], $event->getPayload());

        $serialised = serialize($event);
        self::assertStringNotContainsString('client@example.test', $serialised);
        self::assertStringNotContainsString('Client Test', $serialised);
        self::assertStringNotContainsString('Paris', $serialised);
    }

    public function testTypeNonTraiteDonneUneChargeUtileVide(): void
    {
        $payload = (string) json_encode([
            'id' => 'evt_test_2',
            'object' => 'event',
            'type' => 'checkout.session.expired',
            'livemode' => false,
            'created' => 1_800_000_000,
            'data' => ['object' => ['id' => 'cs_test_2', 'customer_email' => 'client@example.test']],
        ]);

        $event = $this->parser()->parse($this->request($payload, $this->sign($payload)), self::SECRET);

        self::assertInstanceOf(\Symfony\Component\RemoteEvent\RemoteEvent::class, $event);
        self::assertSame('checkout.session.expired', $event->getName());
        self::assertSame('evt_test_2', $event->getId());
        self::assertSame([], $event->getPayload());
    }

    /** @return iterable<string, array{0: string}> */
    public static function signaturesRejetees(): iterable
    {
        yield 'signature fausse' => ['faux'];
        yield 'horodatage trop ancien' => ['ancien'];
        yield 'mauvais secret' => ['autre_secret'];
        yield 'en-tête absent' => ['absent'];
    }

    #[DataProvider('signaturesRejetees')]
    public function testSignatureInvalideEstRejetee(string $cas): void
    {
        $payload = $this->completedPayload();
        $signature = match ($cas) {
            'faux' => 't='.time().',v1='.str_repeat('0', 64),
            'ancien' => $this->sign($payload, time() - 301),
            'autre_secret' => $this->sign($payload, null, 'whsec_autre_secret'),
            default => null,
        };

        try {
            $this->parser()->parse($this->request($payload, $signature), self::SECRET);
            self::fail('Une RejectWebhookException était attendue.');
        } catch (RejectWebhookException $e) {
            self::assertSame(406, $e->getStatusCode());
        }
    }

    public function testMethodeGetEstRejetee(): void
    {
        $payload = $this->completedPayload();

        $this->expectException(RejectWebhookException::class);
        $this->parser()->parse($this->request($payload, $this->sign($payload), 'GET'), self::SECRET);
    }

    public function testCorpsNonJsonEstRejete(): void
    {
        $payload = 'pas du json';

        $this->expectException(RejectWebhookException::class);
        $this->parser()->parse($this->request($payload, $this->sign($payload)), self::SECRET);
    }

    public function testCorpsTropVolumineuxDonne413(): void
    {
        $payload = (string) json_encode(['remplissage' => str_repeat('a', StripeRequestParser::MAX_BODY_BYTES)]);

        try {
            $this->parser()->parse($this->request($payload, $this->sign($payload)), self::SECRET);
            self::fail('Une RejectWebhookException était attendue.');
        } catch (RejectWebhookException $e) {
            self::assertSame(413, $e->getStatusCode());
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function secretsRefuses(): iterable
    {
        yield 'vide' => [''];
        yield 'sans préfixe whsec_' => ['secret_quelconque'];
        yield 'factice' => ['whsec_FAUX_a_remplacer_dans_env_local'];
    }

    #[DataProvider('secretsRefuses')]
    public function testSecretNonConfigureEstRefuseMemeAvecUneSignatureCoherente(string $secret): void
    {
        $payload = $this->completedPayload();

        try {
            // Signature calculée avec ce même secret : elle serait valide si le contrôle de format n'existait pas.
            $this->parser()->parse($this->request($payload, $this->sign($payload, null, $secret)), $secret);
            self::fail('Une RejectWebhookException était attendue.');
        } catch (RejectWebhookException $e) {
            self::assertSame(406, $e->getStatusCode());
        }
    }

    public function testNonConfigureEtSignatureInvalideDonnentLaMemeReponse(): void
    {
        $payload = $this->completedPayload();

        $messages = [];
        foreach ([
            'non configuré' => [self::SECRET_FAUX_POUR_TEST, $this->sign($payload, null, self::SECRET_FAUX_POUR_TEST)],
            'signature invalide' => [self::SECRET, 't='.time().',v1='.str_repeat('0', 64)],
        ] as $cas => [$secret, $signature]) {
            try {
                $this->parser()->parse($this->request($payload, $signature), $secret);
                self::fail('Une RejectWebhookException était attendue.');
            } catch (RejectWebhookException $e) {
                $messages[$cas] = [$e->getStatusCode(), $e->getMessage()];
            }
        }

        self::assertSame($messages['non configuré'], $messages['signature invalide'], 'Aucune différence visible entre « non configuré » et « signature invalide » (P9).');
        self::assertSame(406, $messages['signature invalide'][0]);
    }
}
