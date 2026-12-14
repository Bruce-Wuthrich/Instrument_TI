<?php

declare(strict_types=1);

namespace App\Tests\Service\Payment;

use App\Entity\StripeProcessedEvent;
use App\Enum\AutoRefundReason;
use App\Enum\StripeEventOutcome;
use App\Factory\OrderFactory;
use App\Payment\Stripe\StripeApi;
use App\Service\Payment\Stripe\StripePendingRefundRetrier;
use App\Tests\Support\InMemoryStripeApi;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Reprise planifiée des remboursements Stripe en attente (ADR 0010, révision 1, P2) : API en mémoire, base réelle. */
final class StripePendingRefundRetrierTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function api(): InMemoryStripeApi
    {
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);

        return $api;
    }

    private function retrier(): StripePendingRefundRetrier
    {
        return self::getContainer()->get(StripePendingRefundRetrier::class);
    }

    /** Événement `refund_pending` dont la dernière mise à jour remonte à `$minutes` minutes. */
    private function evenementEnAttente(string $id, int $minutes, StripeEventOutcome $issue = StripeEventOutcome::RefundPending): StripeProcessedEvent
    {
        $order = OrderFactory::createOne();
        $evenement = (new StripeProcessedEvent($id, 'checkout.session.completed', $order, StripeEventOutcome::Ignored))
            ->withStripeReferences('cs_'.$id, 'pi_'.$id)
            ->markRefundPending(AutoRefundReason::Expired);
        $this->em()->persist($evenement);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement(
            'UPDATE stripe_processed_events SET outcome = ?, updated_at = ? WHERE id = ?',
            [$issue->value, (new \DateTimeImmutable(sprintf('-%d minutes', $minutes)))->format('Y-m-d H:i:s'), $evenement->getId()->toBinary()],
        );
        $this->em()->clear();

        return $evenement;
    }

    private function issue(StripeProcessedEvent $evenement): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT outcome FROM stripe_processed_events WHERE id = ?', [$evenement->getId()->toBinary()]);
    }

    public function testRelanceLesRemboursementsEnAttenteDepuisPlusDeTrenteMinutes(): void
    {
        $ancien = $this->evenementEnAttente('evt_ancien', 45);

        $rapport = $this->retrier()->retry();

        self::assertSame(['retried' => 1, 'skipped' => 0, 'failed' => 0], $rapport);
        self::assertSame('refunded', $this->issue($ancien));
        self::assertCount(1, $this->api()->refunds);
        self::assertSame('pi_evt_ancien', $this->api()->refunds[0]['paymentIntent']);
        self::assertSame('refund-pi_evt_ancien', $this->api()->refunds[0]['idempotencyKey']);
    }

    public function testNeToucheNiLesEvenementsRecentsNiLesAutresIssues(): void
    {
        $recent = $this->evenementEnAttente('evt_recent', 10);
        $termine = $this->evenementEnAttente('evt_termine', 90, StripeEventOutcome::Refunded);
        $manuel = $this->evenementEnAttente('evt_manuel', 90, StripeEventOutcome::ManualReview);

        $rapport = $this->retrier()->retry();

        self::assertSame(['retried' => 0, 'skipped' => 0, 'failed' => 0], $rapport);
        self::assertSame('refund_pending', $this->issue($recent), 'Moins de 30 minutes : le message initial a encore sa chance.');
        self::assertSame('refunded', $this->issue($termine));
        self::assertSame('manual_review', $this->issue($manuel));
        self::assertSame([], $this->api()->refunds);
    }

    public function testUnePanneTransitoireLaisseLEvenementEnAttenteEtReserveLeCreneau(): void
    {
        $ancien = $this->evenementEnAttente('evt_panne', 60);
        $this->api()->failNextWithTransient('refundPaymentIntent');

        $rapport = $this->retrier()->retry();

        self::assertSame(['retried' => 0, 'skipped' => 0, 'failed' => 1], $rapport);
        self::assertSame('refund_pending', $this->issue($ancien));

        // L'événement a été réservé (updatedAt = maintenant) : un passage immédiat ne le reprend pas.
        self::assertSame(['retried' => 0, 'skipped' => 0, 'failed' => 0], $this->retrier()->retry());
        self::assertSame([], $this->api()->refunds);
    }

    public function testUnRefusDefinitifMarqueLEvenementEnEchecSansBoucler(): void
    {
        $ancien = $this->evenementEnAttente('evt_refus', 60);
        $this->api()->failNextWithDefinitive('refundPaymentIntent', 'charge_disputed');

        $rapport = $this->retrier()->retry();

        self::assertSame(1, $rapport['failed']);
        self::assertSame('refund_failed', $this->issue($ancien));
        self::assertSame(['retried' => 0, 'skipped' => 0, 'failed' => 0], $this->retrier()->retry());
    }

    public function testLaReservationAtomiqueEmpecheUneSecondeReprise(): void
    {
        $ancien = $this->evenementEnAttente('evt_course', 60);
        $depot = self::getContainer()->get(\App\Repository\StripeProcessedEventRepository::class);
        $evenement = $depot->findOneByEventId('evt_course');
        $maintenant = new \DateTimeImmutable();
        $avant = $maintenant->modify('-30 minutes');

        self::assertTrue($depot->claimPendingRefund($evenement, $avant, $maintenant));
        self::assertFalse($depot->claimPendingRefund($evenement, $avant, $maintenant), 'Le second passage ne doit rien réserver.');
        self::assertSame('refund_pending', $this->issue($ancien));
    }

    public function testLaLimiteBorneLeNombreDeReprises(): void
    {
        $this->evenementEnAttente('evt_l1', 60);
        $this->evenementEnAttente('evt_l2', 61);
        $this->evenementEnAttente('evt_l3', 62);

        $rapport = $this->retrier()->retry(2);

        self::assertSame(2, $rapport['retried']);
        self::assertCount(2, $this->api()->refunds);
    }

    public function testLaCommandeRelanceEtRapporte(): void
    {
        $this->evenementEnAttente('evt_cmd', 60);
        $application = new Application(self::bootKernel());
        $commande = $application->find('app:stripe:retry-pending-refunds');

        $testeur = new CommandTester($commande);
        $code = $testeur->execute([]);

        self::assertSame(0, $code);
        self::assertStringContainsString('1 remboursement(s) relancé(s), 0 ignoré(s), 0 en échec.', $testeur->getDisplay());
        self::assertSame(2, $testeur->execute(['--limit' => '0']), 'Une limite invalide est refusée.');
    }
}
