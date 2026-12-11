<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Entity\Order;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Order\OrderPaymentDeadline;
use App\Service\PriceFormatter;
use App\Workflow\BlockerMessageFactory;
use App\Workflow\OrderGuardSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Gardes `checkout` et `pay` : codes de blocage et cas limites (étape 12). */
final class OrderGuardSubscriberTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private WorkflowInterface $workflow;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->workflow = self::getContainer()->get('state_machine.order_process');
    }

    /** @return list<string> */
    private function codes(Order $order, string $transition): array
    {
        return array_map(static fn ($b) => $b->getCode(), iterator_to_array($this->workflow->buildTransitionBlockerList($order, $transition)));
    }

    public function testCheckoutRefuseUnTotalNul(): void
    {
        $gratuit = ProductFactory::createOne(['priceInCents' => 0, 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::new()->inCart()->create(['lines' => [[$gratuit, 2]]]);

        self::assertFalse($this->workflow->can($order, 'checkout'));
        self::assertContains('order_total_invalid', $this->codes($order, 'checkout'), 'Un total nul doit bloquer le passage en caisse.');
    }

    public function testCheckoutRefuseUneCommandeVideAvecLesDeuxCodesDeBlocage(): void
    {
        $order = OrderFactory::new()->inCart()->create(['lines' => []]);

        $codes = $this->codes($order, 'checkout');

        self::assertContains('order_empty', $codes);
        self::assertContains('order_total_invalid', $codes);
    }

    public function testCheckoutAu20MillionsMoinsUnCentEstAccepteEtAu20MillionsPlusUnCentRefuse(): void
    {
        $produit = ProductFactory::createOne(['priceInCents' => 2_000_000_001, 'stock' => 5, 'isPublished' => true]);
        $depasse = OrderFactory::new()->inCart()->create(['lines' => [[$produit, 1]]]);
        $limite = ProductFactory::createOne(['priceInCents' => 2_000_000_000, 'stock' => 5, 'isPublished' => true]);
        $ok = OrderFactory::new()->inCart()->create(['lines' => [[$limite, 1]]]);

        self::assertContains('order_total_too_high', $this->codes($depasse, 'checkout'));
        self::assertNotContains('order_total_too_high', $this->codes($ok, 'checkout'));
    }

    public function testPayCumuleLesBlocagesDeToutesLesLignes(): void
    {
        $depublie = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $epuise = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$depublie, 1], [$epuise, 3]]]);
        $depublie->setIsPublished(false);
        $epuise->setStock(2);
        self::getContainer()->get('doctrine')->getManager()->flush();

        $codes = $this->codes($order, 'pay');

        self::assertContains('product_unpublished', $codes);
        self::assertContains('product_out_of_stock', $codes);
    }

    public function testMessageDePlafondRecoitLeMontantEnParametreEtLeFormateSelonLaLangue(): void
    {
        $produit = ProductFactory::createOne(['priceInCents' => 2_000_000_001, 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::new()->inCart()->create(['lines' => [[$produit, 1]]]);

        $blocage = null;
        foreach ($this->workflow->buildTransitionBlockerList($order, 'checkout') as $b) {
            if ('order_total_too_high' === $b->getCode()) {
                $blocage = $b;
            }
        }
        self::assertNotNull($blocage);
        // Le plafond vient de la constante, en centimes (entier), jamais d'un texte en dur.
        self::assertSame(['max' => OrderGuardSubscriber::MAX_ORDER_TOTAL_IN_CENTS], $blocage->getParameters());

        $translator = self::getContainer()->get('translator');
        $formatter = self::getContainer()->get(PriceFormatter::class);
        $message = self::getContainer()->get(BlockerMessageFactory::class)->create($blocage);

        foreach (['fr', 'en', 'es', 'nl'] as $langue) {
            $attendu = $formatter->format(OrderGuardSubscriber::MAX_ORDER_TOTAL_IN_CENTS, $langue);
            $texte = $message->trans($translator, $langue);
            self::assertStringContainsString($attendu, $texte, $langue);
            self::assertStringNotContainsString('{max}', $texte, $langue);
        }
    }

    public function testMessageDeStockInsuffisantIndiqueLesQuantites(): void
    {
        $p = ProductFactory::createOne(['name' => 'Archet rare', 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$p, 4]]]);
        $p->setStock(1);
        self::getContainer()->get('doctrine')->getManager()->flush();

        // Les blocages portent une clé et des paramètres, traduits à l'affichage.
        $translator = self::getContainer()->get('translator');
        $messages = array_map(static fn ($b) => $translator->trans($b->getMessage(), $b->getParameters()), iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'pay')));

        self::assertStringContainsString('Archet rare', $messages[0]);
        self::assertStringContainsString('4 demandé', $messages[0]);
        self::assertStringContainsString('1 disponible', $messages[0]);
    }

    public function testLesGardesIgnorentUnSujetQuiNEstPasUneCommande(): void
    {
        $garde = new OrderGuardSubscriber(new OrderPaymentDeadline(new NativeClock(), 'PT24H'));
        $workflow = $this->workflow;
        $transition = new Transition('pay', 'pending_payment', 'paid');

        foreach (['guardCheckout', 'guardPay'] as $methode) {
            $event = new GuardEvent(new \stdClass(), new Marking(['pending_payment' => 1]), $transition, $workflow);
            $garde->$methode($event);
            self::assertFalse($event->isBlocked(), sprintf('%s ne doit rien bloquer pour un sujet étranger.', $methode));
        }
    }
}
