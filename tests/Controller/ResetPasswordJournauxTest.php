<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Le jeton de réinitialisation n'apparaît jamais dans les journaux Monolog (ADR 0008, révision 3), y compris quand
 * la requête se termine par une exception : le processeur s'applique avant les handlers (donc avant le tampon de
 * `fingers_crossed`, publié en production lors d'une erreur).
 */
final class ResetPasswordJournauxTest extends WebTestCase
{
    /** Canaux qui voient passer la requête (routeur, erreurs, sécurité, application). */
    private const CANAUX = ['logger', 'monolog.logger.request', 'monolog.logger.php', 'monolog.logger.security'];

    private TestHandler $journal;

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

    private function creerClient(): KernelBrowser
    {
        $client = static::createClient();
        // Même conteneur pour toutes les requêtes du test : le handler de capture reste branché.
        $client->disableReboot();
        $client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
        $this->journal = new TestHandler();
        foreach (self::CANAUX as $id) {
            $logger = self::getContainer()->get($id);
            self::assertInstanceOf(Logger::class, $logger);
            $logger->pushHandler($this->journal);
        }

        return $client;
    }

    private function jeton(): string
    {
        return substr(bin2hex(random_bytes(20)), 0, 40);
    }

    /** Tous les enregistrements capturés, au format JSON de la production (traces comprises). */
    private function journalEnJson(): string
    {
        $format = new JsonFormatter();
        $format->includeStacktraces(true);
        $texte = '';
        foreach ($this->journal->getRecords() as $record) {
            $texte .= $format->format($record);
        }

        return $texte;
    }

    private function assertJetonAbsent(string $jeton): void
    {
        self::assertNotSame([], $this->journal->getRecords(), 'Des journaux doivent avoir été écrits.');
        $texte = $this->journalEnJson();
        self::assertStringNotContainsString($jeton, $texte, 'Jeton complet.');
        self::assertStringNotContainsString(substr($jeton, 20), $texte, 'Partie secrète (vérificateur).');
    }

    #[DataProvider('chemins')]
    public function testLeJournalDuRouteurNeContientPasLeJeton(string $langue, string $segment): void
    {
        $client = $this->creerClient();
        $jeton = $this->jeton();

        $client->request('GET', sprintf('/%s/%s/%s', $langue, $segment, $jeton));

        self::assertResponseRedirects();
        self::assertTrue($this->journal->hasInfoThatContains('Matched route'), 'Le journal du routeur doit être écrit (et masqué).');
        $this->assertJetonAbsent($jeton);
        $routeur = array_values(array_filter($this->journal->getRecords(), static fn ($r): bool => str_starts_with($r->message, 'Matched route')))[0];
        self::assertSame('***', $routeur->context['route_parameters']['token']);
        self::assertSame(sprintf('http://localhost/%s/%s/***', $langue, $segment), $routeur->context['request_uri']);
    }

    #[DataProvider('chemins')]
    public function testUneExceptionPendantLaRequeteNeFaitPasFuirLeJeton(string $langue, string $segment): void
    {
        $client = $this->creerClient();
        $jeton = $this->jeton();
        // Panne simulée après le routage, avec l'URL complète dans le message de l'exception.
        self::getContainer()->get('event_dispatcher')->addListener(KernelEvents::CONTROLLER, static function (ControllerEvent $event): void {
            // Pas la sous-requête du contrôleur d'erreur, qui doit pouvoir rendre la page 500.
            if (!$event->isMainRequest()) {
                return;
            }

            throw new \RuntimeException('Panne simulée sur '.$event->getRequest()->getUri());
        });

        $client->request('GET', sprintf('/%s/%s/%s', $langue, $segment, $jeton));

        self::assertResponseStatusCodeSame(500);
        self::assertTrue($this->journal->hasCriticalThatContains('Panne simulée'), 'L\'exception non rattrapée doit être journalisée.');
        $this->assertJetonAbsent($jeton);
    }

    public function testUneRouteIntrouvableAvecUnJetonNeLeFaitPasFuir(): void
    {
        $client = $this->creerClient();
        $jeton = $this->jeton();

        // Segment supplémentaire : aucune route, le message de NotFoundHttpException contient l'URL.
        $client->request('GET', '/fr/reinitialiser-mot-de-passe/'.$jeton.'/suite');

        self::assertResponseStatusCodeSame(404);
        $this->assertJetonAbsent($jeton);
    }
}
