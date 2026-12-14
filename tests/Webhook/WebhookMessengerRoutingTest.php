<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Routage Messenger du webhook Stripe (ADR 0010, §7) : `async` (traité par le worker, réponse HTTP immédiate) hors test,
 * `sync` en test seulement. La configuration réellement résolue est lue par `debug:config` dans l'environnement voulu.
 */
final class WebhookMessengerRoutingTest extends TestCase
{
    private const MESSAGE = 'Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage';

    /** @return array<string, mixed> */
    private function configuration(string $environnement, string $chemin): array
    {
        $process = new Process(
            [\PHP_BINARY, 'bin/console', 'debug:config', 'framework', $chemin, '--format=json', '--no-interaction'],
            \dirname(__DIR__, 2),
            ['APP_ENV' => $environnement, 'APP_DEBUG' => '0' === $environnement ? '0' : '1'],
        );
        $process->setTimeout(120);
        $process->mustRun();

        /** @var array<string, mixed> $json */
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);

        return $json;
    }

    /** @return iterable<string, array{string}> */
    public static function environnementsHorsTest(): iterable
    {
        yield 'développement' => ['dev'];
    }

    #[DataProvider('environnementsHorsTest')]
    public function testLeWebhookEstTraiteParLeWorkerHorsTest(string $environnement): void
    {
        $routage = $this->configuration($environnement, 'messenger.routing');

        self::assertArrayHasKey(self::MESSAGE, $routage, 'ConsumeRemoteEventMessage doit être routé.');
        self::assertSame(['stripe_webhooks'], $routage[self::MESSAGE]['senders'], 'Hors test, le webhook doit être traité en asynchrone (worker), sur sa file dédiée.');
    }

    public function testEnTestLeWebhookEstTraiteImmediatement(): void
    {
        $routage = $this->configuration('test', 'messenger.routing');

        self::assertSame(['sync'], $routage[self::MESSAGE]['senders']);
    }

    public function testLeTransportAsyncReessaieTroisFoisPuisVersLeTransportEnEchec(): void
    {
        $messenger = $this->configuration('dev', 'messenger');

        self::assertSame(3, $messenger['transports']['async']['retry_strategy']['max_retries'], 'Trois réessais avant le transport « failed » (ADR 0010, §8.3).');
        self::assertSame('failed', $messenger['failure_transport']);
        self::assertSame('doctrine://default?queue_name=failed', $messenger['transports']['failed']['dsn']);
    }

    public function testLeTransportDesWebhooksReessaieSixFoisAvecUnDelaiCroissant(): void
    {
        $messenger = $this->configuration('dev', 'messenger');
        $transport = $messenger['transports']['stripe_webhooks'];

        self::assertSame(6, $transport['retry_strategy']['max_retries']);
        self::assertSame(60000, $transport['retry_strategy']['delay'], 'Premier réessai après une minute.');
        self::assertSame(3, $transport['retry_strategy']['multiplier']);
        self::assertSame('stripe_webhooks', $transport['options']['queue_name'], 'File distincte du transport async.');
    }
}
