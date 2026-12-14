<?php

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\MaskedException;
use App\Log\ResetPasswordTokenProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Masquage du jeton de réinitialisation dans les enregistrements Monolog (ADR 0008, révision 3). */
final class ResetPasswordTokenProcessorTest extends TestCase
{
    private const JETON = 'AbCdEfGhIjKlMnOpQrSt0123456789UvWxYzAbCd';

    /** @param array<mixed> $context */
    private function record(string $message, array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, $message, $context, $extra);
    }

    /** Format de la production (`monolog.formatter.json`), traces comprises. */
    private function enJson(LogRecord $record): string
    {
        $format = new JsonFormatter();
        $format->includeStacktraces(true);

        return $format->format($record);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function chemins(): iterable
    {
        yield 'fr' => ['fr', 'reinitialiser-mot-de-passe'];
        yield 'en' => ['en', 'reset-password'];
        yield 'es' => ['es', 'restablecer-contrasena'];
        yield 'nl' => ['nl', 'wachtwoord-herstellen'];
    }

    #[DataProvider('chemins')]
    public function testLeJournalDuRouteurEstMasqueDansLesQuatreLangues(string $langue, string $segment): void
    {
        $uri = sprintf('http://localhost/%s/%s/%s', $langue, $segment, self::JETON);
        $record = $this->record('Matched route "{route}".', [
            'route' => 'app_reset_password.'.$langue,
            'route_parameters' => ['_route' => 'app_reset_password.'.$langue, '_locale' => $langue, 'token' => self::JETON],
            'request_uri' => $uri,
            'method' => 'GET',
        ]);

        $masque = (new ResetPasswordTokenProcessor())($record);

        self::assertSame('***', $masque->context['route_parameters']['token']);
        self::assertSame(sprintf('http://localhost/%s/%s/***', $langue, $segment), $masque->context['request_uri']);
        self::assertSame($langue, $masque->context['route_parameters']['_locale']);
        self::assertStringNotContainsString(substr(self::JETON, 20), $this->enJson($masque));
    }

    public function testLeMessageLExtraEtLesExceptionsSontMasques(): void
    {
        $precedente = new \LogicException('cause /en/reset-password/'.self::JETON.'?x=1', 3);
        $exception = new \RuntimeException('No route found for "GET http://h/fr/reinitialiser-mot-de-passe/'.self::JETON.'/x"', 7, $precedente);
        $record = $this->record(
            'Uncaught PHP Exception: "GET /nl/wachtwoord-herstellen/'.self::JETON.'"',
            ['exception' => $exception, 'niveau' => ['url' => '/es/restablecer-contrasena/'.self::JETON]],
            ['url' => '/fr/reinitialiser-mot-de-passe/'.self::JETON],
        );

        $masque = (new ResetPasswordTokenProcessor())($record);

        self::assertSame('Uncaught PHP Exception: "GET /nl/wachtwoord-herstellen/***"', $masque->message);
        self::assertSame('/es/restablecer-contrasena/***', $masque->context['niveau']['url']);
        self::assertSame('/fr/reinitialiser-mot-de-passe/***', $masque->extra['url']);
        $e = $masque->context['exception'];
        self::assertInstanceOf(MaskedException::class, $e);
        self::assertSame(\RuntimeException::class, $e->originalClass);
        self::assertSame('RuntimeException: No route found for "GET http://h/fr/reinitialiser-mot-de-passe/***/x"', $e->getMessage());
        self::assertSame(7, $e->getCode());
        self::assertSame($exception->getFile(), $e->getFile());
        self::assertSame($exception->getLine(), $e->getLine());
        self::assertSame('LogicException: cause /en/reset-password/***?x=1', $e->getPrevious()?->getMessage());
        self::assertStringNotContainsString(substr(self::JETON, 20), $this->enJson($masque));
    }

    public function testLesAutresJournauxNeSontPasModifies(): void
    {
        $exception = new \RuntimeException('Panne sans jeton');
        $record = $this->record('Matched route "{route}".', [
            'route' => 'app_product_show.fr',
            'route_parameters' => ['_route' => 'app_product_show.fr', 'token' => 'abc', 'id' => '0193'],
            'request_uri' => 'http://localhost/fr/produit/0193',
            'exception' => $exception,
            'sans_jeton' => 'http://localhost/fr/reinitialiser-mot-de-passe',
        ], ['url' => '/fr/mot-de-passe-oublie']);

        $resultat = (new ResetPasswordTokenProcessor())($record);

        self::assertSame($record, $resultat, 'Même instance : rien n\'est modifié.');
        self::assertSame('abc', $resultat->context['route_parameters']['token'], 'Le paramètre token d\'une autre route reste intact.');
        self::assertSame($exception, $resultat->context['exception']);
    }

    public function testUnJetonNulDeLaRouteSansJetonResteNul(): void
    {
        $record = $this->record('Matched route "{route}".', [
            'route' => 'app_reset_password.fr',
            'route_parameters' => ['_route' => 'app_reset_password.fr', 'token' => null],
            'request_uri' => 'http://localhost/fr/reinitialiser-mot-de-passe',
        ]);

        self::assertSame($record, (new ResetPasswordTokenProcessor())($record));
    }
}
