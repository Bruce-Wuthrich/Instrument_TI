<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Entity\Order;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\Stripe\StripeApi;
use App\Tests\Support\InMemoryStripeApi;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Parcours de base du webhook Stripe de bout en bout (transport `sync` en test) ; le testeur complète. */
final class StripeWebhookSmokeTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private const SECRET = 'whsec_cle_de_test_locale_sans_valeur';

    private function envoyer(KernelBrowser $client, string $eventId, Order $order, int $amount, string $paymentIntent = 'pi_test_1'): void
    {
        $uuid = $order->getId()->toRfc4122();
        $payload = (string) json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => time(),
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'amount_total' => $amount,
                'currency' => 'eur',
                'client_reference_id' => $uuid,
                'metadata' => ['order_id' => $uuid, 'app_instance' => 'instance-de-test'],
                'payment_intent' => $paymentIntent,
            ]],
        ]);
        $t = time();
        $client->request('POST', '/webhook/stripe', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, self::SECRET),
        ], $payload);
    }

    private function enBase(Order $order, string $colonne): mixed
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT '.$colonne.' FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    public function testPaiementAppliqueUneSeuleFoisMemeRedelivre(): void
    {
        $client = static::createClient();
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 2]]]);

        $this->envoyer($client, 'evt_test_a', $order, $order->getTotalInCents());
        self::assertResponseStatusCodeSame(202);
        self::assertSame([], $client->getResponse()->headers->getCookies(), 'Aucun cookie ne doit être émis.');
        self::assertSame('paid', $this->enBase($order, 'status'));
        self::assertSame('stripe', $this->enBase($order, 'payment_provider'));
        self::assertSame('pi_test_1', $this->enBase($order, 'payment_reference'));
        self::assertEmailCount(1);

        // Redélivrance du même événement : aucun effet, aucun second email.
        $this->envoyer($client, 'evt_test_a', $order, $order->getTotalInCents());
        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0, message: 'Le compteur est propre à la dernière requête : aucun second email.');
        self::assertSame(1, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM stripe_processed_events'));
    }

    public function testMontantIncoherentEstRembourseSansChangerLaCommande(): void
    {
        $client = static::createClient();
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);

        $this->envoyer($client, 'evt_test_b', $order, $order->getTotalInCents() + 1, 'pi_test_b');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('pending_payment', $this->enBase($order, 'status'));
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);
        self::assertCount(1, $api->refunds);
        self::assertSame('pi_test_b', $api->refunds[0]['paymentIntent']);
        self::assertSame('refunded', self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT outcome FROM stripe_processed_events WHERE event_id = ?', ['evt_test_b']));
        self::assertEmailCount(1);
    }

    public function testSignatureInvalideDonne406EtRienEnBase(): void
    {
        $client = static::createClient();
        $client->request('POST', '/webhook/stripe', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1='.str_repeat('0', 64),
        ], '{"id":"evt_test_c","type":"checkout.session.completed"}');

        self::assertResponseStatusCodeSame(406);
        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM stripe_processed_events'));
    }
}
