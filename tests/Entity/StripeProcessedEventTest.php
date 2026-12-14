<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\StripeProcessedEvent;
use App\Enum\AutoRefundReason;
use App\Enum\StripeEventOutcome;
use App\Factory\OrderFactory;
use App\Repository\StripeProcessedEventRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Journal d'idempotence du webhook Stripe (ADR 0010, §13) : entité, contraintes de base et dépôt. */
final class StripeProcessedEventTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function depot(): StripeProcessedEventRepository
    {
        return self::getContainer()->get(StripeProcessedEventRepository::class);
    }

    public function testUnNouvelEvenementEstIdentifieParUnUuidV7(): void
    {
        $evenement = new StripeProcessedEvent('evt_1', 'checkout.session.completed', null, StripeEventOutcome::Ignored);

        self::assertInstanceOf(UuidV7::class, $evenement->getId());
        self::assertSame('evt_1', $evenement->getEventId());
        self::assertSame('checkout.session.completed', $evenement->getEventType());
        self::assertNull($evenement->getOrder());
        self::assertNull($evenement->getRefundReason());
        self::assertNull($evenement->getRefundId());
        self::assertEquals($evenement->getCreatedAt(), $evenement->getUpdatedAt());
    }

    public function testLesIssuesSuccessivesSontEnregistreesAvecLeurMotifEtLeRemboursement(): void
    {
        $evenement = new StripeProcessedEvent('evt_2', 'checkout.session.completed', null, StripeEventOutcome::Ignored);

        $evenement->markApplied();
        self::assertSame(StripeEventOutcome::Applied, $evenement->getOutcome());

        $evenement->markRefundPending(AutoRefundReason::Expired);
        self::assertSame(StripeEventOutcome::RefundPending, $evenement->getOutcome());
        self::assertSame(AutoRefundReason::Expired, $evenement->getRefundReason());

        $evenement->markRefunded('re_test_1');
        self::assertSame(StripeEventOutcome::Refunded, $evenement->getOutcome());
        self::assertSame('re_test_1', $evenement->getRefundId());

        $evenement->markRefundFailed();
        self::assertSame(StripeEventOutcome::RefundFailed, $evenement->getOutcome());

        $evenement->markIgnored();
        self::assertSame(StripeEventOutcome::Ignored, $evenement->getOutcome());
    }

    public function testChaqueChangementDIssueMetAJourLaDateDeModification(): void
    {
        $evenement = new StripeProcessedEvent('evt_3', 'checkout.session.completed', null, StripeEventOutcome::Ignored);
        $creation = $evenement->getCreatedAt();
        usleep(5_000);

        $evenement->markApplied();

        self::assertEquals($creation, $evenement->getCreatedAt(), 'La date de création est figée.');
        self::assertGreaterThan($creation, $evenement->getUpdatedAt());
    }

    public function testRoundTripEnBaseAvecCommandeEtReferencesStripe(): void
    {
        $order = OrderFactory::createOne();
        $evenement = (new StripeProcessedEvent('evt_4', 'checkout.session.completed', $order, StripeEventOutcome::Ignored))
            ->withStripeReferences('cs_test_4', 'pi_test_4')
            ->markRefundPending(AutoRefundReason::OutOfStock);
        $this->em()->persist($evenement);
        $this->em()->flush();
        $this->em()->clear();

        $relu = $this->depot()->findOneByEventId('evt_4');

        self::assertNotNull($relu);
        self::assertSame('cs_test_4', $relu->getCheckoutSessionId());
        self::assertSame('pi_test_4', $relu->getPaymentIntentId());
        self::assertSame(StripeEventOutcome::RefundPending, $relu->getOutcome());
        self::assertSame(AutoRefundReason::OutOfStock, $relu->getRefundReason());
        self::assertTrue($relu->getOrder()?->getId()->equals($order->getId()));
        $brut = $this->em()->getConnection()->fetchAssociative('SELECT outcome, refund_reason FROM stripe_processed_events WHERE event_id = ?', ['evt_4']);
        self::assertSame(['outcome' => 'refund_pending', 'refund_reason' => 'out_of_stock'], $brut, 'Valeurs stockées : celles de l\'ADR.');
    }

    public function testLeDepotRetrouveUnEvenementParSonIdentifiantStripe(): void
    {
        $this->em()->persist(new StripeProcessedEvent('evt_5', 'checkout.session.expired', null, StripeEventOutcome::Ignored));
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame('checkout.session.expired', $this->depot()->findOneByEventId('evt_5')?->getEventType());
        self::assertNull($this->depot()->findOneByEventId('evt_inconnu'));
    }

    public function testLIdentifiantStripeEstUniqueEnBase(): void
    {
        $this->em()->persist(new StripeProcessedEvent('evt_6', 'checkout.session.completed', null, StripeEventOutcome::Ignored));
        $this->em()->flush();
        $this->em()->persist(new StripeProcessedEvent('evt_6', 'checkout.session.completed', null, StripeEventOutcome::Applied));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->em()->flush();
    }

    public function testUneCommandeAvecDesEvenementsNePeutPasEtreSupprimee(): void
    {
        $order = OrderFactory::createOne();
        $this->em()->persist(new StripeProcessedEvent('evt_7', 'checkout.session.completed', $order, StripeEventOutcome::Applied));
        $this->em()->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->em()->getConnection()->executeStatement('DELETE FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    public function testLaTableNeContientAucuneDonneePersonnelle(): void
    {
        $colonnes = array_map(
            static fn (array $c): string => $c['Field'],
            $this->em()->getConnection()->fetchAllAssociative('SHOW COLUMNS FROM stripe_processed_events'),
        );

        self::assertEqualsCanonicalizing(
            ['id', 'event_id', 'event_type', 'order_id', 'checkout_session_id', 'payment_intent_id', 'outcome', 'refund_reason', 'refund_id', 'refund_status', 'created_at', 'updated_at'],
            $colonnes,
            'Aucune colonne d\'email, de nom ou d\'adresse dans le journal des événements.',
        );
    }

    public function testRevueManuelleEstUnEtatTerminalAvecSonMotif(): void
    {
        $evenement = (new StripeProcessedEvent('evt_m', 'checkout.session.completed', null, StripeEventOutcome::Ignored))
            ->markManualReview(AutoRefundReason::OrderNotFound);

        self::assertSame(StripeEventOutcome::ManualReview, $evenement->getOutcome());
        self::assertSame(AutoRefundReason::OrderNotFound, $evenement->getRefundReason());
        self::assertTrue($evenement->getOutcome()->isFinal(), 'Aucun retraitement ni reprise planifiée.');
        self::assertLessThanOrEqual(20, \strlen(StripeEventOutcome::ManualReview->value), 'Doit tenir dans la colonne outcome VARCHAR(20) : aucune migration.');
    }

    public function testLesEnumerationsCorrespondentALADR(): void
    {
        self::assertEqualsCanonicalizing(
            ['applied', 'ignored', 'refund_pending', 'refund_processing', 'refunded', 'refund_failed', 'manual_review'],
            array_map(static fn (StripeEventOutcome $o): string => $o->value, StripeEventOutcome::cases()),
        );
        self::assertEqualsCanonicalizing(
            ['expired', 'order_cancelled', 'out_of_stock', 'already_paid', 'amount_mismatch', 'order_not_found'],
            array_map(static fn (AutoRefundReason $r): string => $r->value, AutoRefundReason::cases()),
        );
    }
}
