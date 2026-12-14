<?php

declare(strict_types=1);

namespace App\Tests\Service\Payment;

use App\Entity\Order;
use App\Entity\StripeProcessedEvent;
use App\Enum\AutoRefundReason;
use App\Enum\OrderStatus;
use App\Enum\StripeEventOutcome;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentProvider;
use App\Payment\RefundStatus;
use App\Payment\Stripe\StripeApi;
use App\Service\Admin\OrderTransitionException;
use App\Service\Admin\OrderTransitionHandler;
use App\Service\Payment\Stripe\StripeAutomaticRefunder;
use App\Service\Payment\Stripe\StripeRefundReconciler;
use App\Tests\Support\InMemoryStripeApi;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * STRIPE-REFUND-STATUS-001 : seul un remboursement Stripe `succeeded` finalise (événement `refunded`, commande
 * « Remboursée »). `pending` / `requires_action` sont enregistrés puis réconciliés ; `failed` / `canceled` sont des
 * échecs (intervention). API Stripe en mémoire, base réelle, aucun réseau.
 */
final class StripeRefundStatusTest extends KernelTestCase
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

    private function evenementARembourser(string $id): StripeProcessedEvent
    {
        $order = OrderFactory::createOne();
        $evenement = (new StripeProcessedEvent($id, 'checkout.session.completed', $order, StripeEventOutcome::Ignored))
            ->withStripeReferences('cs_'.$id, 'pi_'.$id)
            ->markRefundPending(AutoRefundReason::Expired);
        $this->em()->persist($evenement);
        $this->em()->flush();

        return $evenement;
    }

    /** @return array{0: string, 1: ?string} issue et statut de remboursement en base */
    private function etatEvenement(StripeProcessedEvent $evenement): array
    {
        /** @var array{outcome: string, refund_status: ?string} $ligne */
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT outcome, refund_status FROM stripe_processed_events WHERE id = ?', [$evenement->getId()->toBinary()]);

        return [$ligne['outcome'], $ligne['refund_status']];
    }

    private function commandeStripePayee(string $paymentIntent = 'pi_test_bo'): Order
    {
        $order = OrderFactory::new()->paid()->create(['lines' => [[ProductFactory::createOne(['stock' => 10, 'isPublished' => true]), 1]]]);
        $order->recordPayment(PaymentProvider::Stripe, $paymentIntent, 'cs_test_bo');
        $this->em()->flush();

        return $order;
    }

    /** @return array{0: string, 1: ?string, 2: ?string} statut, référence et statut du remboursement en base */
    private function etatCommande(Order $order): array
    {
        /** @var array{status: string, refund_reference: ?string, refund_status: ?string} $ligne */
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT status, refund_reference, refund_status FROM orders WHERE id = ?', [$order->getId()->toBinary()]);

        return [$ligne['status'], $ligne['refund_reference'], $ligne['refund_status']];
    }

    /** Seul email possible ici : celui du remboursement automatique. */
    private function emailsDeRemboursement(): int
    {
        return \count(self::getMailerMessages());
    }

    // --- Remboursement automatique (webhook) -------------------------------------------------------------------

    public function testRemboursementAutomatiqueSucceededFinalise(): void
    {
        $evenement = $this->evenementARembourser('evt_ok');
        $this->api()->refundStatus = RefundStatus::Succeeded;

        self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);

        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertSame(1, $this->emailsDeRemboursement(), 'Email au client seulement quand l\'argent est rendu.');
    }

    /** @return iterable<string, array{RefundStatus}> */
    public static function statutsIntermediaires(): iterable
    {
        yield 'pending' => [RefundStatus::Pending];
        yield 'requires_action' => [RefundStatus::RequiresAction];
    }

    #[DataProvider('statutsIntermediaires')]
    public function testRemboursementAutomatiqueIntermediaireNEstPasUnSucces(RefundStatus $statut): void
    {
        $evenement = $this->evenementARembourser('evt_'.$statut->value);
        $this->api()->refundStatus = $statut;

        self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);

        self::assertSame(['refund_processing', $statut->value], $this->etatEvenement($evenement), 'Jamais « refunded » avant succeeded ; requires_action reste explicite.');
        self::assertSame(InMemoryStripeApi::refundIdFor('pi_evt_'.$statut->value), $evenement->getRefundId(), 'Identifiant conservé pour la réconciliation.');
        self::assertSame(0, $this->emailsDeRemboursement(), 'Aucun email tant que le remboursement n\'est pas confirmé.');
    }

    /** @return iterable<string, array{RefundStatus}> */
    public static function statutsEchec(): iterable
    {
        yield 'failed' => [RefundStatus::Failed];
        yield 'canceled' => [RefundStatus::Canceled];
    }

    #[DataProvider('statutsEchec')]
    public function testRemboursementAutomatiqueEnEchecDemandeUneIntervention(RefundStatus $statut): void
    {
        $evenement = $this->evenementARembourser('evt_'.$statut->value);
        $this->api()->refundStatus = $statut;

        try {
            self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
            self::fail('Une UnrecoverableMessageHandlingException était attendue.');
        } catch (UnrecoverableMessageHandlingException) {
        }

        self::assertSame(['refund_failed', $statut->value], $this->etatEvenement($evenement));
        self::assertSame(0, $this->emailsDeRemboursement());
    }

    // --- Réconciliation planifiée des remboursements automatiques -------------------------------------------------

    /** @return iterable<string, array{RefundStatus, string}> */
    public static function issuesDeReconciliation(): iterable
    {
        yield 'succeeded' => [RefundStatus::Succeeded, 'refunded'];
        yield 'failed' => [RefundStatus::Failed, 'refund_failed'];
        yield 'canceled' => [RefundStatus::Canceled, 'refund_failed'];
        yield 'pending' => [RefundStatus::Pending, 'refund_processing'];
        yield 'requires_action' => [RefundStatus::RequiresAction, 'refund_processing'];
    }

    #[DataProvider('issuesDeReconciliation')]
    public function testLaReconciliationAppliqueLeStatutActuelDuRemboursementAutomatique(RefundStatus $actuel, string $issueAttendue): void
    {
        $evenement = $this->evenementARembourser('evt_rec');
        $api = $this->api();
        $api->refundStatus = RefundStatus::Pending;
        self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
        $api->refundStatuses[(string) $evenement->getRefundId()] = $actuel;

        $rapport = self::getContainer()->get(StripeRefundReconciler::class)->reconcile();

        self::assertSame([$issueAttendue, $actuel->value], $this->etatEvenement($evenement));
        self::assertSame(['pi_evt_rec'], $api->retrievedRefundStates, 'Tous les remboursements de l\'intention de paiement sont relus.');
        self::assertSame(RefundStatus::Succeeded === $actuel ? 1 : 0, $this->emailsDeRemboursement());
        self::assertSame(0, $rapport['errors']);
    }

    public function testUnePanneDeRelectureLaisseLeRemboursementEnCours(): void
    {
        $evenement = $this->evenementARembourser('evt_panne');
        $api = $this->api();
        $api->refundStatus = RefundStatus::Pending;
        self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
        $api->failNextWithTransient('retrieveRefundState');

        $rapport = self::getContainer()->get(StripeRefundReconciler::class)->reconcile();

        self::assertSame(1, $rapport['errors']);
        self::assertSame(['refund_processing', 'pending'], $this->etatEvenement($evenement), 'Repris au passage suivant.');
    }

    // --- Remboursement depuis le back-office ------------------------------------------------------------------

    public function testRemboursementBackOfficeSucceededPasseLaCommandeARemboursee(): void
    {
        $order = $this->commandeStripePayee();
        $this->api()->refundStatus = RefundStatus::Succeeded;

        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');

        self::assertSame(['refunded', InMemoryStripeApi::refundIdFor('pi_test_bo'), 'succeeded'], $this->etatCommande($order));
    }

    #[DataProvider('statutsIntermediaires')]
    public function testRemboursementBackOfficeIntermediaireLaisseLaCommandePayee(RefundStatus $statut): void
    {
        $order = $this->commandeStripePayee();
        $this->api()->refundStatus = $statut;

        $message = self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');

        self::assertSame(['paid', InMemoryStripeApi::refundIdFor('pi_test_bo'), $statut->value], $this->etatCommande($order), 'Jamais « Remboursée » avant succeeded.');
        self::assertStringContainsString($statut->value, $message, 'L\'administrateur voit le statut réel (requires_action explicite).');
    }

    #[DataProvider('statutsEchec')]
    public function testRemboursementBackOfficeEnEchecLaisseLaCommandeInchangee(RefundStatus $statut): void
    {
        $order = $this->commandeStripePayee();
        $this->api()->refundStatus = $statut;

        try {
            self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertStringContainsString('refund_'.$statut->value, $e->getMessage());
        }

        self::assertSame(['paid', null, null], $this->etatCommande($order));
    }

    /** @return iterable<string, array{RefundStatus, string, string}> */
    public static function reconciliationsBackOffice(): iterable
    {
        yield 'succeeded' => [RefundStatus::Succeeded, 'refunded', 'succeeded'];
        yield 'failed' => [RefundStatus::Failed, 'paid', 'failed'];
        yield 'canceled' => [RefundStatus::Canceled, 'paid', 'canceled'];
        yield 'pending' => [RefundStatus::Pending, 'paid', 'pending'];
        yield 'requires_action' => [RefundStatus::RequiresAction, 'paid', 'requires_action'];
    }

    #[DataProvider('reconciliationsBackOffice')]
    public function testLaReconciliationFinaliseOuEchoueLeRemboursementDuBackOffice(RefundStatus $actuel, string $statutCommande, string $statutRemboursement): void
    {
        $order = $this->commandeStripePayee();
        $api = $this->api();
        $api->refundStatus = RefundStatus::Pending;
        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');
        $reference = InMemoryStripeApi::refundIdFor('pi_test_bo');
        $api->refundStatuses[$reference] = $actuel;

        self::getContainer()->get(StripeRefundReconciler::class)->reconcile();

        self::assertSame([$statutCommande, $reference, $statutRemboursement], $this->etatCommande($order));
        self::assertSame(['pi_test_bo'], $api->retrievedRefundStates);
    }

    public function testLaReconciliationNeRelitNiLesRemboursementsTerminesNiLesCommandesFactices(): void
    {
        $terminee = $this->commandeStripePayee('pi_test_fini');
        $this->api()->refundStatus = RefundStatus::Succeeded;
        self::getContainer()->get(OrderTransitionHandler::class)->apply($terminee, 'refund');
        OrderFactory::new()->paid()->create();

        $rapport = self::getContainer()->get(StripeRefundReconciler::class)->reconcile();

        self::assertSame([], $this->api()->retrievedRefundStates);
        self::assertSame(['succeeded' => 0, 'failed' => 0, 'in_progress' => 0, 'errors' => 0], $rapport);
        self::assertSame(OrderStatus::Refunded->value, $this->etatCommande($terminee)[0]);
    }

    // --- Concurrence et idempotence (un seul passage à `refunded`, un seul email) --------------------------------

    public function testDeuxReconciliationsConcurrentesNeFinalisentQuUneFoisEtNEnvoientQuUnEmail(): void
    {
        $evenement = $this->evenementARembourser('evt_conc');
        $api = $this->api();
        $api->refundStatus = RefundStatus::Pending;
        $refunder = self::getContainer()->get(StripeAutomaticRefunder::class);
        $refunder->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
        $api->refundStatuses[(string) $evenement->getRefundId()] = RefundStatus::Succeeded;

        // Pendant la relecture réseau de la première passe, une seconde passe réconcilie le même événement jusqu'au bout.
        $imbrique = false;
        $api->beforeNetworkCall = static function (string $methode) use (&$imbrique, $refunder, $evenement): void {
            if ('retrieveRefundState' === $methode && !$imbrique) {
                $imbrique = true;
                $refunder->reconcile($evenement);
            }
        };

        $refunder->reconcile($evenement);

        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertCount(2, $api->retrievedRefundStates, 'Les deux passes ont relu le remboursement.');
        self::assertSame(1, $this->emailsDeRemboursement(), 'Un seul email : la seconde finalisation est refusée sous verrou.');
    }

    public function testUneCopiePerimeeDejaFinaliseeEnBaseNEnvoiePasDeSecondEmail(): void
    {
        $evenement = $this->evenementARembourser('evt_perime');
        $api = $this->api();
        $api->refundStatus = RefundStatus::Pending;
        $refunder = self::getContainer()->get(StripeAutomaticRefunder::class);
        $refunder->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
        $api->refundStatuses[(string) $evenement->getRefundId()] = RefundStatus::Succeeded;
        // Un autre processus a déjà finalisé l'événement ; la copie en mémoire est restée `refund_processing`.
        $this->em()->getConnection()->executeStatement("UPDATE stripe_processed_events SET outcome = 'refunded', refund_status = 'succeeded' WHERE id = ?", [$evenement->getId()->toBinary()]);

        $refunder->reconcile($evenement);
        self::getContainer()->get(StripeRefundReconciler::class)->reconcile();

        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertSame(0, $this->emailsDeRemboursement(), 'Revalidation sous verrou : aucune nouvelle finalisation.');
    }

    public function testUnRemboursementConcurrentDuMemeEvenementNEnvoieQuUnEmail(): void
    {
        $evenement = $this->evenementARembourser('evt_double');
        $api = $this->api();
        $refunder = self::getContainer()->get(StripeAutomaticRefunder::class);
        $orderId = $evenement->getOrder()?->getId()->toRfc4122() ?? '';
        // Redélivrance du webhook et reprise planifiée simultanées : la seconde passe finalise pendant l'appel de la première.
        $imbrique = false;
        $api->beforeNetworkCall = static function (string $methode) use (&$imbrique, $refunder, $evenement, $orderId): void {
            if ('refundPaymentIntent' === $methode && !$imbrique) {
                $imbrique = true;
                $refunder->refund($evenement, $orderId, 1999);
            }
        };

        $refunder->refund($evenement, $orderId, 1999);

        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertCount(2, $api->refunds, 'Même clé d\'idempotence côté Stripe : un seul remboursement réel.');
        self::assertSame(1, $this->emailsDeRemboursement());
    }

    // --- Rapprochement agrégé : TOUS les remboursements de l'intention de paiement ---------------------------------

    /** Événement `refund_processing` (remboursement créé en `pending`) de l'intention de paiement `pi_{id}`. */
    private function evenementEnCours(string $id): StripeProcessedEvent
    {
        $evenement = $this->evenementARembourser($id);
        $this->api()->refundStatus = RefundStatus::Pending;
        self::getContainer()->get(StripeAutomaticRefunder::class)->refund($evenement, $evenement->getOrder()?->getId()->toRfc4122() ?? '', 1999);
        self::assertSame(StripeEventOutcome::RefundProcessing, $evenement->getOutcome());

        return $evenement;
    }

    /** @param list<array{string, RefundStatus, int}> $remboursements */
    private function remboursementsChezStripe(string $paymentIntent, array $remboursements): void
    {
        $this->api()->amountsReceived[$paymentIntent] = 10000;
        $this->api()->paymentIntentRefunds[$paymentIntent] = array_map(static fn (array $r): array => ['id' => $r[0], 'status' => $r[1], 'amount' => $r[2]], $remboursements);
    }

    private function rapprocher(): void
    {
        self::assertSame(0, self::getContainer()->get(StripeRefundReconciler::class)->reconcile()['errors']);
    }

    public function testRapprochementAgregeNeFinaliseQueQuandLesReussisCouvrentLeMontant(): void
    {
        $evenement = $this->evenementEnCours('evt_multi');

        $this->remboursementsChezStripe('pi_evt_multi', [['re_6', RefundStatus::Pending, 6000], ['re_4', RefundStatus::RequiresAction, 4000]]);
        $this->rapprocher();
        self::assertSame(['refund_processing', 'requires_action'], $this->etatEvenement($evenement), 'État en cours le plus prudent.');

        $this->remboursementsChezStripe('pi_evt_multi', [['re_6', RefundStatus::Pending, 6000], ['re_4', RefundStatus::Succeeded, 4000]]);
        $this->rapprocher();
        self::assertSame(['refund_processing', 'pending'], $this->etatEvenement($evenement), 'Le 4000 a réussi mais le 6000 reste pending : pas finalisé.');
        self::assertSame(0, $this->emailsDeRemboursement());

        $this->remboursementsChezStripe('pi_evt_multi', [['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::Succeeded, 4000]]);
        $this->rapprocher();
        $this->rapprocher();
        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertSame(1, $this->emailsDeRemboursement(), 'Finalisé une seule fois : un seul email.');
        self::assertCount(3, $this->api()->retrievedRefundStates, 'Plus aucune relecture une fois finalisé.');
    }

    public function testRapprochementAgregeOrdreInverse(): void
    {
        $evenement = $this->evenementEnCours('evt_inv');

        $this->remboursementsChezStripe('pi_evt_inv', [['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::RequiresAction, 4000]]);
        $this->rapprocher();
        self::assertSame(['refund_processing', 'requires_action'], $this->etatEvenement($evenement), 'Le 6000 a réussi mais le 4000 attend une action : pas finalisé.');
        self::assertSame(0, $this->emailsDeRemboursement());

        $this->remboursementsChezStripe('pi_evt_inv', [['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::Succeeded, 4000]]);
        $this->rapprocher();
        $this->rapprocher();
        self::assertSame(['refunded', 'succeeded'], $this->etatEvenement($evenement));
        self::assertSame(1, $this->emailsDeRemboursement());
    }

    /** @return iterable<string, array{list<array{string, RefundStatus, int}>, string, string}> */
    public static function echecsMixtes(): iterable
    {
        yield 'succeeded 6000 + failed 4000' => [[['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::Failed, 4000]], 'refund_failed', 'failed'];
        yield 'succeeded 6000 + canceled 4000' => [[['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::Canceled, 4000]], 'refund_failed', 'canceled'];
        yield 'failed 10000 + canceled 10000' => [[['re_f', RefundStatus::Failed, 10000], ['re_c', RefundStatus::Canceled, 10000]], 'refund_failed', 'failed'];
        yield 'failed 4000 + pending 6000 + succeeded 4000 : encore en cours' => [[['re_f', RefundStatus::Failed, 4000], ['re_p', RefundStatus::Pending, 6000], ['re_s', RefundStatus::Succeeded, 4000]], 'refund_processing', 'pending'];
        yield 'succeeded 10000 + canceled 4000 : finalisé' => [[['re_s', RefundStatus::Succeeded, 10000], ['re_c', RefundStatus::Canceled, 4000]], 'refunded', 'succeeded'];
    }

    /** @param list<array{string, RefundStatus, int}> $remboursements */
    #[DataProvider('echecsMixtes')]
    public function testRapprochementAgregeAvecEchecsMixtes(array $remboursements, string $issue, string $statut): void
    {
        $evenement = $this->evenementEnCours('evt_mixte');
        $this->remboursementsChezStripe('pi_evt_mixte', $remboursements);

        $this->rapprocher();

        self::assertSame([$issue, $statut], $this->etatEvenement($evenement), 'failed / canceled ne couvrent jamais ; échec = intervention (refund_failed).');
        self::assertSame('refunded' === $issue ? 1 : 0, $this->emailsDeRemboursement());
    }

    public function testRapprochementAgregeDuRemboursementBackOffice(): void
    {
        $order = $this->commandeStripePayee('pi_bo_multi');
        $this->api()->refundStatus = RefundStatus::Pending;
        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');
        $reference = InMemoryStripeApi::refundIdFor('pi_bo_multi');

        $this->remboursementsChezStripe('pi_bo_multi', [['re_6', RefundStatus::Pending, 6000], ['re_4', RefundStatus::Succeeded, 4000]]);
        $this->rapprocher();
        self::assertSame(['paid', $reference, 'pending'], $this->etatCommande($order), 'Succès partiel : la commande reste payée.');

        $this->remboursementsChezStripe('pi_bo_multi', [['re_6', RefundStatus::Succeeded, 6000], ['re_4', RefundStatus::Succeeded, 4000]]);
        $this->rapprocher();
        $this->rapprocher();
        self::assertSame(['refunded', $reference, 'succeeded'], $this->etatCommande($order));
        self::assertSame(['pi_bo_multi', 'pi_bo_multi'], $this->api()->retrievedRefundStates, 'Relu sur l\'intention de paiement, plus après la finalisation.');
    }

    public function testAucunAppelReseauDuRapprochementSousTransaction(): void
    {
        $this->evenementEnCours('evt_tx');
        $order = $this->commandeStripePayee('pi_tx_bo');
        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'refund');
        $this->remboursementsChezStripe('pi_evt_tx', [['re_6', RefundStatus::Succeeded, 10000]]);
        $this->remboursementsChezStripe('pi_tx_bo', [['re_7', RefundStatus::Succeeded, 10000]]);
        $connexion = $this->em()->getConnection();
        $appels = [];
        $this->api()->beforeNetworkCall = static function (string $methode) use ($connexion, &$appels): void {
            $appels[] = [$methode, $connexion->isTransactionActive()];
        };

        $this->rapprocher();

        self::assertSame([['retrieveRefundState', false], ['retrieveRefundState', false]], $appels);
    }
}
