<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Order;
use App\Factory\OrderFactory;
use App\Service\Order\OrderPaymentDeadline;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Règle unique d'expiration d'une commande en attente de paiement (ADR 0007), horloge figée. */
final class OrderPaymentDeadlineTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const MAINTENANT = '2026-12-11 12:00:00';

    private function delai(string $ttl = 'PT24H', string $maintenant = self::MAINTENANT): OrderPaymentDeadline
    {
        return new OrderPaymentDeadline(new MockClock(new \DateTimeImmutable($maintenant)), $ttl);
    }

    private function commandeCreeeLe(string $date): Order
    {
        return OrderFactory::createOne(['createdAt' => new \DateTimeImmutable($date)]);
    }

    /** @return iterable<string, array{string}> */
    public static function ttlInvalides(): iterable
    {
        yield 'texte quelconque' => ['abc'];
        yield 'chaîne vide' => [''];
        yield 'durée nulle en secondes' => ['PT0S'];
        yield 'durée nulle en jours' => ['P0D'];
        yield 'durée négative' => ['PT-1H'];
        yield 'nombre sans préfixe ISO 8601' => ['24'];
        yield 'un mois' => ['P1M'];
        yield 'un an' => ['P1Y'];
        yield 'un mois et un jour' => ['P1M1D'];
        yield 'sous le minimum (4 min 59 s)' => ['PT4M59S'];
        yield 'au-dessus du maximum (7 jours et 1 s)' => ['P7DT1S'];
        yield 'au-dessus du maximum (8 jours)' => ['P8D'];
        yield 'secondes non multiples de 60' => ['PT5M30S'];
        yield 'fraction de seconde' => ['PT1H0.5S'];
    }

    #[DataProvider('ttlInvalides')]
    public function testUnTtlInvalideOuNulEstRefuseDesLaConstruction(string $ttl): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ORDER_PAYMENT_TTL invalide');

        $this->delai($ttl);
    }

    public function testLEcheanceEstLaDateDeCreationPlusLeTtl(): void
    {
        $commande = $this->commandeCreeeLe('2026-12-10 08:30:00');

        $echeance = $this->delai('PT24H')->expiresAt($commande);

        self::assertSame('2026-12-11 08:30:00', $echeance->format('Y-m-d H:i:s'), 'L\'échéance doit être createdAt + 24 h.');
        self::assertSame('2026-12-10 14:30:00', $this->delai('PT6H')->expiresAt($commande)->format('Y-m-d H:i:s'), 'Le TTL configuré doit être respecté.');
    }

    public function testUneCommandeDe23h59m59sNEstPasExpiree(): void
    {
        $commande = $this->commandeCreeeLe('2026-12-10 12:00:01');

        self::assertFalse($this->delai()->isPassed($commande), 'À 24 h moins une seconde, le délai n\'est pas dépassé.');
    }

    public function testUneCommandeDe24hPileEstExpireeBorneIncluse(): void
    {
        $commande = $this->commandeCreeeLe('2026-12-10 12:00:00');

        self::assertTrue($this->delai()->isPassed($commande), 'À 24 h pile, la commande doit être considérée comme expirée.');
    }

    public function testUneCommandeDe24hEtUneSecondeEstExpiree(): void
    {
        $commande = $this->commandeCreeeLe('2026-12-10 11:59:59');

        self::assertTrue($this->delai()->isPassed($commande));
    }

    public function testLeCutoffEstMaintenantMoinsLeTtl(): void
    {
        $cutoff = $this->delai('PT24H')->cutoff();

        self::assertSame('2026-12-10 12:00:00', $cutoff->format('Y-m-d H:i:s'));
    }

    public function testLeCutoffEtIsPassedUtilisentLaMemeBorne(): void
    {
        $delai = $this->delai();
        $cutoff = $delai->cutoff();

        $surLaBorne = $this->commandeCreeeLe($cutoff->format('Y-m-d H:i:s'));
        $juste = $this->commandeCreeeLe($cutoff->modify('+1 second')->format('Y-m-d H:i:s'));

        self::assertTrue($surLaBorne->getCreatedAt() <= $cutoff && $delai->isPassed($surLaBorne), 'createdAt == cutoff : expirée selon les deux méthodes.');
        self::assertFalse($juste->getCreatedAt() <= $cutoff || $delai->isPassed($juste), 'createdAt > cutoff : non expirée selon les deux méthodes.');
    }

    /** @return iterable<string, array{string}> */
    public static function ttlValides(): iterable
    {
        yield 'minimum PT5M' => ['PT5M'];
        yield 'maximum P7D' => ['P7D'];
        yield 'maximum en heures' => ['PT168H'];
        yield 'PT90M' => ['PT90M'];
        yield 'PT30M' => ['PT30M'];
        yield 'PT24H' => ['PT24H'];
        yield 'P1DT1H' => ['P1DT1H'];
    }

    #[DataProvider('ttlValides')]
    public function testLesBornesSontInclusivesEtLesDureesValidesAcceptees(string $ttl): void
    {
        $delai = $this->delai($ttl);

        self::assertGreaterThan(0, $delai->cutoff()->getTimestamp());
    }

    public function testLesDureesExactesEnSecondes(): void
    {
        $commande = $this->commandeCreeeLe('2026-12-10 08:00:00');

        self::assertSame('2026-12-10 09:30:00', $this->delai('PT90M')->expiresAt($commande)->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-10 08:30:00', $this->delai('PT30M')->expiresAt($commande)->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-17 08:00:00', $this->delai('P7D')->expiresAt($commande)->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-11 10:30:00', $this->delai('PT90M')->cutoff()->format('Y-m-d H:i:s'));
    }

    public function testLeMessageIndiqueLaValeurRecueEtLesBornes(): void
    {
        try {
            $this->delai('P1M');
            self::fail('P1M aurait dû être refusé.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('P1M', $e->getMessage());
        }

        try {
            $this->delai('PT4M59S');
            self::fail('PT4M59S aurait dû être refusé.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('PT4M59S', $e->getMessage());
            self::assertStringContainsString('PT5M', $e->getMessage());
            self::assertStringContainsString('P7D', $e->getMessage());
        }
    }

    /** Le changement d'heure (31 mars 2026, Europe/Paris) ne décale pas l'échéance : durée fixe en secondes. */
    public function testLEcheanceEstCoherenteAvecIsPassedAuChangementDHeure(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $creation = new \DateTimeImmutable('2026-03-28 12:00:00', $zone);
        $delai = new OrderPaymentDeadline(new MockClock(new \DateTimeImmutable('2026-03-29 12:00:00', $zone)), 'P1D');
        $commande = OrderFactory::createOne(['createdAt' => $creation]);

        self::assertSame(86400, $delai->expiresAt($commande)->getTimestamp() - $creation->getTimestamp());
        self::assertTrue($delai->isPassed($commande) === ($commande->getCreatedAt() <= $delai->cutoff()));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function dureesAffichees(): iterable
    {
        yield 'PT24H' => ['PT24H', 'hours', 24];
        yield 'P2D' => ['P2D', 'hours', 48];
        yield 'PT60M' => ['PT60M', 'hours', 1];
        yield 'PT90M' => ['PT90M', 'minutes', 90];
        yield 'PT30M' => ['PT30M', 'minutes', 30];
        yield 'PT5M' => ['PT5M', 'minutes', 5];
    }

    #[DataProvider('dureesAffichees')]
    public function testDisplayDurationEstExacte(string $ttl, string $unite, int $nombre): void
    {
        self::assertSame(['unit' => $unite, 'count' => $nombre], $this->delai($ttl)->displayDuration());
    }

    public function testLeServiceDuConteneurUtiliseLeTtlParDefautDe24Heures(): void
    {
        self::bootKernel();

        self::assertSame(24, self::getContainer()->get(OrderPaymentDeadline::class)->displayDuration()['count']);
    }
}
