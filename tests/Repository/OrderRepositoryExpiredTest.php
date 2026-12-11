<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Repository\OrderRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** `findExpiredPendingPaymentIds` : sélection légère des commandes expirées (ADR 0007). */
final class OrderRepositoryExpiredTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function depot(): OrderRepository
    {
        return self::getContainer()->get(OrderRepository::class);
    }

    /** @param list<Uuid> $ids */
    private function enChaines(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);
    }

    private function coupure(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('-24 hours');
    }

    public function testSeulesLesCommandesEnAttenteAnciennesSontSelectionnees(): void
    {
        $ancienne = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);
        $recente = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-2 hours')]);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50));

        self::assertSame([$ancienne->getId()->toRfc4122()], $ids, 'Seule la commande en attente de plus de 24 h doit être sélectionnée.');
        self::assertNotContains($recente->getId()->toRfc4122(), $ids);
    }

    public function testLesAnciennesCommandesPayeesExpedieesOuAnnuleesSontExclues(): void
    {
        $ancienne = new \DateTimeImmutable('-40 hours');
        OrderFactory::createOne(['status' => OrderStatus::Paid, 'createdAt' => $ancienne]);
        OrderFactory::createOne(['status' => OrderStatus::Shipped, 'createdAt' => $ancienne]);
        OrderFactory::createOne(['status' => OrderStatus::Cancelled, 'createdAt' => $ancienne]);
        OrderFactory::createOne(['status' => OrderStatus::Refunded, 'createdAt' => $ancienne]);
        $attendue = OrderFactory::createOne(['createdAt' => $ancienne]);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50));

        self::assertSame([$attendue->getId()->toRfc4122()], $ids, 'Les commandes déjà payées, expédiées, annulées ou remboursées ne doivent jamais être candidates.');
    }

    public function testLaBorneEstIncluse(): void
    {
        $coupure = new \DateTimeImmutable('2026-12-10 12:00:00');
        $surLaBorne = OrderFactory::createOne(['createdAt' => $coupure]);
        OrderFactory::createOne(['createdAt' => $coupure->modify('+1 second')]);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($coupure, 50));

        self::assertSame([$surLaBorne->getId()->toRfc4122()], $ids, 'createdAt <= cutoff : la borne est incluse, une seconde plus tard non.');
    }

    public function testLOrdreEstLesPlusAnciennesDAbordPuisParIdentifiant(): void
    {
        $milieu = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-28 hours')]);
        $plusAncienne = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-50 hours')]);
        $derniere = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-26 hours')]);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50));

        self::assertSame([
            $plusAncienne->getId()->toRfc4122(),
            $milieu->getId()->toRfc4122(),
            $derniere->getId()->toRfc4122(),
        ], $ids, 'Tri attendu : createdAt croissant.');
    }

    public function testEgaliteDeDateDepartageeParLIdentifiantCroissant(): void
    {
        $date = new \DateTimeImmutable('-30 hours');
        $a = OrderFactory::createOne(['createdAt' => $date]);
        $b = OrderFactory::createOne(['createdAt' => $date]);
        $c = OrderFactory::createOne(['createdAt' => $date]);
        $attendu = $this->enChaines([$a->getId(), $b->getId(), $c->getId()]);
        sort($attendu);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50));

        self::assertSame($attendu, $ids, 'À date égale, l\'ordre doit être celui des identifiants (déterministe).');
    }

    public function testLaLimiteBorneLeNombreDeResultatsEnGardantLesPlusAnciennes(): void
    {
        $plusAncienne = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-60 hours')]);
        $deuxieme = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-50 hours')]);
        OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-40 hours')]);

        $ids = $this->enChaines($this->depot()->findExpiredPendingPaymentIds($this->coupure(), 2));

        self::assertSame([$plusAncienne->getId()->toRfc4122(), $deuxieme->getId()->toRfc4122()], $ids);
    }

    public function testAucuneCommandeExpireeDonneUneListeVide(): void
    {
        OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-1 hour')]);

        self::assertSame([], $this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50));
    }

    public function testLesResultatsSontDesUuid(): void
    {
        OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);

        $ids = $this->depot()->findExpiredPendingPaymentIds($this->coupure(), 50);

        self::assertCount(1, $ids);
    }
}
