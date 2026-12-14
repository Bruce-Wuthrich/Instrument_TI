<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Factory\OrderFactory;
use App\Payment\Stripe\StripeApi;
use App\Service\Admin\OrderTransitionHandler;
use App\Tests\Support\InMemoryStripeApi;

/**
 * Annulation depuis le back-office (ADR 0010, révision 1, P6) : la session Stripe ouverte est expirée au mieux
 * même quand la passerelle ACTIVE est la passerelle factice (réglage changé depuis le démarrage du paiement).
 */
final class OrderCancelStripeSessionTest extends AbstractAdminTestCase
{
    private function api(): InMemoryStripeApi
    {
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);

        return $api;
    }

    public function testAnnulerExpireLaSessionStripeMemeAvecLaPasserelleFactriceActive(): void
    {
        $order = OrderFactory::createOne();
        $order->attachStripeCheckoutSession('cs_test_orpheline');
        $this->em()->flush();

        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'cancel');

        self::assertSame('cancelled', $this->sql('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
        self::assertSame(['cs_test_orpheline'], $this->api()->expiredSessions);
    }

    public function testSansSessionStripeAucunAppelStripe(): void
    {
        $order = OrderFactory::createOne();

        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'cancel');

        self::assertSame([], $this->api()->expiredSessions);
    }
}
