<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Payment\RefundStatus;
use App\Payment\Stripe\StripeRefundAggregator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Agrégation des remboursements d'une intention de paiement (montant encaissé : 10000), sans réseau. */
final class StripeRefundAggregatorTest extends TestCase
{
    /** @return iterable<string, array{list<array{string, RefundStatus, int}>, string, RefundStatus}> */
    public static function cas(): iterable
    {
        $s = RefundStatus::Succeeded;
        $p = RefundStatus::Pending;
        $a = RefundStatus::RequiresAction;
        $f = RefundStatus::Failed;
        $c = RefundStatus::Canceled;

        yield 'pending 6000 + requires_action 4000' => [[['re_6', $p, 6000], ['re_4', $a, 4000]], 're_4', $a];
        yield '4000 réussi, 6000 encore pending : pas finalisé' => [[['re_6', $p, 6000], ['re_4', $s, 4000]], 're_6', $p];
        yield 'ordre inversé : 6000 réussi, 4000 encore requires_action' => [[['re_6', $s, 6000], ['re_4', $a, 4000]], 're_4', $a];
        yield 'les deux réussis : finalisé' => [[['re_6', $s, 6000], ['re_4', $s, 4000]], 're_6', $s];
        yield 'requires_action le plus prudent face à pending' => [[['re_6', $p, 6000], ['re_2', $a, 2000], ['re_x', $s, 2000]], 're_2', $a];
        yield 'succeeded 6000 + failed 4000 : échec' => [[['re_6', $s, 6000], ['re_4', $f, 4000]], 're_4', $f];
        yield 'succeeded 6000 + canceled 4000 : annulé' => [[['re_6', $s, 6000], ['re_4', $c, 4000]], 're_4', $c];
        yield 'failed et canceled mixtes : failed d\'abord' => [[['re_c', $c, 10000], ['re_f', $f, 10000]], 're_f', $f];
        yield 'failed 4000 + pending 6000 + succeeded 4000 : en cours' => [[['re_f', $f, 4000], ['re_p', $p, 6000], ['re_s', $s, 4000]], 're_p', $p];
        yield 'succeeded 10000 + canceled 4000 : finalisé' => [[['re_s', $s, 10000], ['re_c', $c, 4000]], 're_s', $s];
        yield 'succès partiel seul : échec' => [[['re_s', $s, 6000]], 're_s', $f];
        yield 'aucun remboursement : échec' => [[], '', $f];
    }

    /** @param list<array{string, RefundStatus, int}> $remboursements */
    #[DataProvider('cas')]
    public function testSeulsLesRemboursementsReussisCouvrantLeMontantFinalisent(array $remboursements, string $id, RefundStatus $statut): void
    {
        $liste = array_map(static fn (array $r): array => ['id' => $r[0], 'status' => $r[1], 'amount' => $r[2]], $remboursements);

        $etat = StripeRefundAggregator::aggregate($liste, 10000);

        self::assertSame([$id, $statut], [$etat->id, $etat->status]);
    }

    public function testUnMontantEncaisseNulNEstJamaisCouvert(): void
    {
        self::assertSame(RefundStatus::Failed, StripeRefundAggregator::aggregate([['id' => 're_s', 'status' => RefundStatus::Succeeded, 'amount' => 0]], 0)->status);
    }
}
