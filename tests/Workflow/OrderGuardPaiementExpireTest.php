<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Entity\Order;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Workflow\OrderGuardSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Garde `pay` : un paiement est refusé une fois le délai de la commande dépassé (ADR 0007), horloge figée. */
final class OrderGuardPaiementExpireTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    private WorkflowInterface $workflow;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 12:00:00'));
        self::bootKernel();
        $this->workflow = self::getContainer()->get('state_machine.order_process');
    }

    /** @return list<string> */
    private function codes(Order $order): array
    {
        return array_map(static fn ($b) => $b->getCode(), iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'pay')));
    }

    private function commandeCreeeLe(string $date): Order
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);

        return OrderFactory::createOne(['createdAt' => new \DateTimeImmutable($date), 'lines' => [[$produit, 1]]]);
    }

    public function testPayEstBloqueeAu24hPileAvecLeCodeDeDelaiDepasse(): void
    {
        $order = $this->commandeCreeeLe('2026-12-10 12:00:00');

        self::assertFalse($this->workflow->can($order, 'pay'));
        self::assertContains(OrderGuardSubscriber::BLOCKER_PAYMENT_EXPIRED, $this->codes($order));
        self::assertSame('order_payment_expired', OrderGuardSubscriber::BLOCKER_PAYMENT_EXPIRED);
    }

    public function testPayEstBloqueeApresLEcheance(): void
    {
        $order = $this->commandeCreeeLe('2026-12-09 08:00:00');

        self::assertFalse($this->workflow->can($order, 'pay'));
        self::assertContains('order_payment_expired', $this->codes($order));
    }

    public function testPayNEstPasBloqueeJusteAvantLEcheance(): void
    {
        $order = $this->commandeCreeeLe('2026-12-10 12:00:01');

        self::assertTrue($this->workflow->can($order, 'pay'), 'À 24 h moins une seconde, le paiement reste possible.');
        self::assertNotContains('order_payment_expired', $this->codes($order));
    }

    public function testLeBlocageDeDelaiSeCumuleAvecLesBlocagesDeStock(): void
    {
        $produit = ProductFactory::createOne(['stock' => 1, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-12-09 12:00:00'), 'lines' => [[$produit, 1]]]);
        $produit->setStock(0);
        self::getContainer()->get('doctrine')->getManager()->flush();

        $codes = $this->codes($order);

        self::assertContains('order_payment_expired', $codes);
        self::assertCount(2, $codes, 'Délai dépassé et stock épuisé doivent être signalés ensemble au niveau du workflow.');
    }

    public function testLeMessageDuBlocageEstTraduit(): void
    {
        $order = $this->commandeCreeeLe('2026-12-09 12:00:00');
        $blocage = iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'pay'))[0];

        $message = self::getContainer()->get(\App\Workflow\BlockerMessageFactory::class)->create($blocage)->trans(self::getContainer()->get('translator'));

        self::assertStringContainsString('délai de paiement', $message);
    }
}
