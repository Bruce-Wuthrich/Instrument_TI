<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentProvider;
use App\Payment\Stripe\StripeApi;
use App\Service\Admin\OrderTransitionException;
use App\Service\Admin\OrderTransitionHandler;
use App\Tests\Support\InMemoryStripeApi;
use App\Tests\Support\StripeWebhookTrait;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Remboursement et annulation depuis le back-office avec la passerelle qui a encaissé (ADR 0010, §11, D11, clôt A10) :
 * l'appel à la passerelle précède la transition, et un refus la laisse inapplicable. API Stripe en mémoire, aucun réseau.
 */
final class OrderRefundGatewayTest extends AbstractAdminTestCase
{
    use StripeWebhookTrait;

    protected function setUp(): void
    {
        // La passerelle des NOUVEAUX paiements est Stripe ; le remboursement suit celle qui a encaissé.
        $this->activerPasserelleStripe();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->restaurerVariables();
        parent::tearDown();
    }

    private function api(): InMemoryStripeApi
    {
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);

        return $api;
    }

    private function handler(): OrderTransitionHandler
    {
        return self::getContainer()->get(OrderTransitionHandler::class);
    }

    private function commandePayee(PaymentProvider $provider, string $reference = 'pi_test_adm'): Order
    {
        $order = OrderFactory::new()->paid()->create(['lines' => [[ProductFactory::createOne(['stock' => 10, 'isPublished' => true]), 1]]]);
        if (PaymentProvider::Stripe === $provider) {
            $order->recordPayment(PaymentProvider::Stripe, $reference, 'cs_test_adm');
            $this->em()->flush();
        }

        return $order;
    }

    private function colonne(Order $order, string $colonne): mixed
    {
        $valeur = $this->sql('SELECT '.$colonne.' FROM orders WHERE id = ?', [$order->getId()->toBinary()]);

        return false === $valeur ? null : $valeur;
    }

    public function testRemboursementFactifEnregistreUneReferenceFactiveSansAppelStripe(): void
    {
        $order = $this->commandePayee(PaymentProvider::Fake);

        $this->handler()->apply($order, 'refund');

        self::assertSame('refunded', $this->colonne($order, 'status'));
        self::assertMatchesRegularExpression('/^FAKE-REFUND-[0-9A-F]{16}$/', (string) $this->colonne($order, 'refund_reference'));
        self::assertSame([], $this->api()->refunds, 'Une commande payée par la passerelle factice ne doit rien envoyer à Stripe.');
    }

    public function testRemboursementStripeUtiliseLaCleDIdempotenceDuPaymentIntent(): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe, 'pi_test_remb_adm');

        $this->handler()->apply($order, 'refund');

        self::assertSame('refunded', $this->colonne($order, 'status'));
        self::assertCount(1, $this->api()->refunds);
        self::assertSame('refund-pi_test_remb_adm', $this->api()->refunds[0]['idempotencyKey']);
        self::assertSame($order->getId()->toRfc4122(), $this->api()->refunds[0]['orderId']);
        self::assertSame('re_test_'.substr(hash('sha256', 'pi_test_remb_adm'), 0, 12), $this->colonne($order, 'refund_reference'), 'La référence du remboursement Stripe est conservée.');
    }

    public function testRemboursementStripeDUneCommandeExpedieeEstAussiPossible(): void
    {
        $order = OrderFactory::new()->shipped()->create();
        $order->recordPayment(PaymentProvider::Stripe, 'pi_test_exp', 'cs_test_exp');
        $this->em()->flush();

        $this->handler()->apply($order, 'refund');

        self::assertSame('refunded', $this->colonne($order, 'status'));
        self::assertCount(1, $this->api()->refunds);
    }

    /** @return iterable<string, array{string}> */
    public static function pannesDeRemboursement(): iterable
    {
        yield 'refus définitif' => ['failNextWithDefinitive'];
        yield 'panne transitoire' => ['failNextWithTransient'];
        yield 'clé non configurée' => ['failNextWithConfiguration'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pannesDeRemboursement')]
    public function testRefusDeLaPasserelleLaisseLaCommandeInchangee(string $panne): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe, 'pi_test_refus_adm');
        $this->api()->$panne('refundPaymentIntent');

        try {
            $this->handler()->apply($order, 'refund');
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertStringContainsString('la commande n\'a pas été modifiée', $e->getMessage());
            self::assertStringContainsString('refusé', $e->getMessage());
        }

        self::assertSame('paid', $this->colonne($order, 'status'), 'La transition ne doit pas être appliquée.');
        self::assertNull($this->colonne($order, 'refund_reference'));
        self::assertTrue($this->handler()->can($order, 'refund'), 'La commande reste remboursable après un refus.');
    }

    public function testRefusAffichePuisUnFlashDangerDansLeBackOffice(): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe, 'pi_test_flash');
        $this->client->disableReboot();
        $page = $this->client->request('GET', '/admin/order/'.$this->uuid($order));
        $jeton = $this->jeton($page, 'refund');
        $this->api()->failNextWithDefinitive('refundPaymentIntent', 'charge_disputed');

        $this->client->request('POST', '/admin/commandes/'.$this->uuid($order).'/transition/refund', ['_token' => $jeton]);

        self::assertResponseRedirects('/admin/order/'.$this->uuid($order));
        $this->client->followRedirect();
        self::assertSelectorExists('.alert-danger, .flash-danger, [class*="danger"]', 'Un message d\'erreur (danger) doit être affiché.');
        self::assertSelectorTextContains('body', 'charge_disputed');
        self::assertSelectorTextContains('body', 'la commande n\'a pas été modifiée');
        self::assertSame('paid', $this->colonne($order, 'status'));
    }

    public function testRemboursementSansMoyenDePaiementConnuEstRefuse(): void
    {
        $order = $this->commandePayee(PaymentProvider::Fake);
        $this->em()->getConnection()->executeStatement('UPDATE orders SET payment_provider = NULL WHERE id = ?', [$order->getId()->toBinary()]);
        $this->em()->refresh($order);

        try {
            $this->handler()->apply($order, 'refund');
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertSame('Moyen de paiement inconnu : remboursement impossible.', $e->getMessage());
        }

        self::assertSame('paid', $this->colonne($order, 'status'));
        self::assertNull($this->colonne($order, 'refund_reference'));
        self::assertSame([], $this->api()->refunds);
    }

    public function testRemboursementConcurrentNeCreeNiSecondRemboursementNiReferenceEcrasee(): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe, 'pi_test_concurrent');
        $this->handler()->apply($order, 'refund');
        $premiere = $this->colonne($order, 'refund_reference');
        // Un autre administrateur vient de rembourser : la copie en mémoire est périmée (« payée »).
        $this->em()->getConnection()->executeStatement("UPDATE orders SET status = 'paid' WHERE id = ?", [$order->getId()->toBinary()]);
        $this->em()->refresh($order);
        $this->em()->getConnection()->executeStatement("UPDATE orders SET status = 'refunded' WHERE id = ?", [$order->getId()->toBinary()]);

        try {
            $this->handler()->apply($order, 'refund');
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertStringContainsString('Remboursée', $e->getMessage());
        }

        self::assertSame('refunded', $this->colonne($order, 'status'));
        self::assertSame($premiere, $this->colonne($order, 'refund_reference'), 'La référence du premier remboursement est conservée.');
        // Même clé d'idempotence côté Stripe : jamais deux remboursements du même paiement.
        self::assertSame(['refund-pi_test_concurrent'], array_unique(array_column($this->api()->refunds, 'idempotencyKey')));
    }

    public function testAnnulerExpireLaSessionStripeOuverte(): void
    {
        $order = OrderFactory::createOne();
        $order->attachStripeCheckoutSession('cs_test_ouverte');
        $this->em()->flush();

        $this->handler()->apply($order, 'cancel');

        self::assertSame('cancelled', $this->colonne($order, 'status'));
        self::assertSame(['cs_test_ouverte'], $this->api()->expiredSessions, 'La session de paiement ouverte doit être expirée au mieux.');
    }

    public function testAnnulerSansSessionNAppelleRienEtUneErreurStripeNeBloquePas(): void
    {
        $sansSession = OrderFactory::createOne();
        $this->handler()->apply($sansSession, 'cancel');
        self::assertSame([], $this->api()->expiredSessions);

        $avecSession = OrderFactory::createOne();
        $avecSession->attachStripeCheckoutSession('cs_test_panne');
        $this->em()->flush();
        $this->api()->failNextWithTransient('expireCheckoutSession');

        $this->handler()->apply($avecSession, 'cancel');

        self::assertSame('cancelled', $this->colonne($avecSession, 'status'), 'L\'annulation aboutit même si l\'expiration échoue.');
    }

    public function testAnnulerNExpireJamaisUneSessionPourUneTransitionImpossible(): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe);
        $order->attachStripeCheckoutSession('cs_test_payee');
        $this->em()->flush();

        try {
            $this->handler()->apply($order, 'cancel');
            self::fail('Annuler une commande payée doit être refusé.');
        } catch (OrderTransitionException) {
        }

        self::assertSame([], $this->api()->expiredSessions);
        self::assertSame(OrderStatus::Paid->value, $this->colonne($order, 'status'));
    }

    public function testRemboursementEffectueMaisCommandeDevenueNonRemboursableEstJournaliseCritiqueEtExpliqueAAdmin(): void
    {
        $order = $this->commandePayee(PaymentProvider::Stripe, 'pi_test_p8');
        $journal = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($journal);
        // Pendant l'appel à Stripe, la commande a changé d'état en base (copie en mémoire périmée : « payée »).
        $this->em()->getConnection()->executeStatement("UPDATE orders SET status = 'cancelled' WHERE id = ?", [$order->getId()->toBinary()]);

        try {
            $this->handler()->apply($order, 'refund');
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertStringContainsString('remboursé chez le prestataire', $e->getMessage());
            self::assertStringContainsString('relancez le remboursement', $e->getMessage());
        }

        self::assertCount(1, $this->api()->refunds, 'Le remboursement a bien eu lieu chez Stripe.');
        self::assertNull($this->colonne($order, 'refund_reference'), 'Rien n\'est enregistré sur la commande.');
        $critiques = array_values(array_filter($journal->getRecords(), static fn ($r): bool => Level::Critical === $r->level));
        self::assertCount(1, $critiques);
        self::assertSame('re_test_'.substr(hash('sha256', 'pi_test_p8'), 0, 12), $critiques[0]->context['refund_reference']);
        self::assertSame($order->getId()->toRfc4122(), $critiques[0]->context['order']);
        self::assertStringNotContainsString('@', print_r($critiques[0]->context, true), 'Aucune donnée personnelle dans le journal.');
    }

    private function jeton(Crawler $page, string $transition): string
    {
        $champ = $page->filter(sprintf('form[action$="/transition/%s"] input[name="_token"]', $transition));
        self::assertCount(1, $champ, 'Le bouton « '.$transition.' » doit être affiché.');

        return (string) $champ->attr('value');
    }
}
