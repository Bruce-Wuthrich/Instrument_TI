<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\OrderPaidSubscriber;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Payment\OrderConfirmationMailer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Effets de `workflow.order_process.completed.pay` isolés du PaymentProcessor (étape 12). */
final class OrderPaidSubscriberTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function evenement(object $sujet): CompletedEvent
    {
        return new CompletedEvent($sujet, new Marking(['paid' => 1]), new Transition('pay', 'pending_payment', 'paid'));
    }

    public function testDecrementeLeStockDeChaqueLigneDatePaidAtSurHorlogeEtMemoriseLEmail(): void
    {
        self::bootKernel();
        $a = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $b = ProductFactory::createOne(['stock' => 4, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$a, 3], [$b, 4]]]);
        $mailer = $this->createMock(OrderConfirmationMailer::class);
        $mailer->expects(self::once())->method('remember')->with($order);
        $horloge = new MockClock('2026-12-08 10:30:00');

        (new OrderPaidSubscriber($horloge, $mailer))->onPaid($this->evenement($order));

        self::assertSame(7, $a->getStock());
        self::assertSame(0, $b->getStock(), 'Le dernier exemplaire doit pouvoir être vendu.');
        self::assertSame($horloge->now()->getTimestamp(), $order->getPaidAt()?->getTimestamp(), 'paidAt doit venir de l\'horloge injectée.');
    }

    public function testIgnoreUnSujetQuiNEstPasUneCommande(): void
    {
        self::bootKernel();
        $mailer = $this->createMock(OrderConfirmationMailer::class);
        $mailer->expects(self::never())->method('remember');

        (new OrderPaidSubscriber(new MockClock(), $mailer))->onPaid($this->evenement(new \stdClass()));

        $this->addToAssertionCount(1);
    }

    public function testUneLigneDontLeProduitAEteSupprimeNeFaitPasPlanter(): void
    {
        self::bootKernel();
        $ok = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $supprime = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$ok, 1], [$supprime, 1]]]);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->remove($supprime);
        $em->flush();
        $em->clear();
        $order = $em->find($order::class, $order->getId());
        $mailer = $this->createStub(OrderConfirmationMailer::class);

        (new OrderPaidSubscriber(new MockClock(), $mailer))->onPaid($this->evenement($order));

        self::assertNotNull($order->getPaidAt());
    }

    public function testUneQuantiteSuperieureAuStockLeveUneExceptionDeDomaineQuiFaitEchouerLaTransaction(): void
    {
        self::bootKernel();
        $p = ProductFactory::createOne(['stock' => 1, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$p, 1]]]);
        $p->setStock(0);
        $mailer = $this->createMock(OrderConfirmationMailer::class);
        $mailer->expects(self::never())->method('remember');

        $this->expectException(\DomainException::class);
        (new OrderPaidSubscriber(new MockClock(), $mailer))->onPaid($this->evenement($order));
    }
}
