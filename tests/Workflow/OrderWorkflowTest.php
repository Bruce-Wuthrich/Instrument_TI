<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderWorkflowTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private WorkflowInterface $workflow;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->workflow = self::getContainer()->get('state_machine.order_process');
    }

    private function commande(OrderStatus $statut): Order
    {
        $factory = OrderFactory::new();
        $factory = match ($statut) {
            OrderStatus::Cart => $factory->inCart(),
            OrderStatus::PendingPayment => $factory->pendingPayment(),
            OrderStatus::Paid => $factory->paid(),
            OrderStatus::Shipped => $factory->shipped(),
            OrderStatus::Cancelled => $factory->cancelled(),
            OrderStatus::Refunded => $factory->refunded(),
        };

        return $factory->create();
    }

    /** @return iterable<string, array{0: OrderStatus, 1: string, 2: OrderStatus}> */
    public static function transitionsAutorisees(): iterable
    {
        yield 'cart vers pending_payment' => [OrderStatus::Cart, 'checkout', OrderStatus::PendingPayment];
        yield 'cart annulée' => [OrderStatus::Cart, 'cancel', OrderStatus::Cancelled];
        yield 'pending_payment payée' => [OrderStatus::PendingPayment, 'pay', OrderStatus::Paid];
        yield 'pending_payment annulée' => [OrderStatus::PendingPayment, 'cancel', OrderStatus::Cancelled];
        yield 'paid expédiée' => [OrderStatus::Paid, 'ship', OrderStatus::Shipped];
        yield 'paid remboursée' => [OrderStatus::Paid, 'refund', OrderStatus::Refunded];
        yield 'shipped remboursée' => [OrderStatus::Shipped, 'refund', OrderStatus::Refunded];
    }

    /** @return iterable<string, array{0: OrderStatus, 1: string}> */
    public static function transitionsInterdites(): iterable
    {
        yield 'pay depuis cart' => [OrderStatus::Cart, 'pay'];
        yield 'ship depuis cart' => [OrderStatus::Cart, 'ship'];
        yield 'ship depuis pending_payment' => [OrderStatus::PendingPayment, 'ship'];
        yield 'checkout depuis pending_payment' => [OrderStatus::PendingPayment, 'checkout'];
        yield 'refund depuis pending_payment' => [OrderStatus::PendingPayment, 'refund'];
        yield 'cancel depuis paid' => [OrderStatus::Paid, 'cancel'];
        yield 'pay depuis paid' => [OrderStatus::Paid, 'pay'];
        yield 'cancel depuis shipped' => [OrderStatus::Shipped, 'cancel'];
        yield 'ship depuis shipped' => [OrderStatus::Shipped, 'ship'];
        foreach (['checkout', 'pay', 'cancel', 'ship', 'refund'] as $t) {
            yield "$t depuis cancelled" => [OrderStatus::Cancelled, $t];
            yield "$t depuis refunded" => [OrderStatus::Refunded, $t];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitionsAutorisees')]
    public function testTransitionAutorisee(OrderStatus $depart, string $transition, OrderStatus $arrivee): void
    {
        $order = $this->commande($depart);

        self::assertTrue($this->workflow->can($order, $transition), sprintf('« %s » doit être possible depuis %s.', $transition, $depart->value));
        $this->workflow->apply($order, $transition);

        self::assertSame($arrivee, $order->getStatus());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitionsInterdites')]
    public function testTransitionInterdite(OrderStatus $depart, string $transition): void
    {
        $order = $this->commande($depart);

        self::assertFalse($this->workflow->can($order, $transition), sprintf('« %s » doit être refusée depuis %s.', $transition, $depart->value));
        try {
            $this->workflow->apply($order, $transition);
            self::fail('Une NotEnabledTransitionException était attendue.');
        } catch (NotEnabledTransitionException) {
            self::assertSame($depart, $order->getStatus(), 'Le statut ne doit pas changer après un refus.');
        }
    }

    public function testGardeCheckoutRefuseUneCommandeVide(): void
    {
        $order = OrderFactory::new()->inCart()->create(['lines' => []]);

        self::assertFalse($this->workflow->can($order, 'checkout'));
        $codes = array_map(static fn ($b) => $b->getCode(), iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'checkout')));
        self::assertContains('order_empty', $codes, 'Une commande sans ligne doit être bloquée.');
        self::assertContains('order_total_invalid', $codes, 'Un total nul doit être bloqué.');
    }

    public function testGardeCheckoutRefuseUnTotalSuperieurA20MillionsDEuros(): void
    {
        $produit = ProductFactory::createOne(['priceInCents' => 500_000_001, 'stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::new()->inCart()->create(['lines' => [[$produit, 4]]]);

        self::assertGreaterThan(2_000_000_000, $order->getTotalInCents());
        self::assertFalse($this->workflow->can($order, 'checkout'));
        $codes = array_map(static fn ($b) => $b->getCode(), iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'checkout')));
        self::assertContains('order_total_too_high', $codes);
    }

    public function testGardeCheckoutAccepteExactement20MillionsDEuros(): void
    {
        $produit = ProductFactory::createOne(['priceInCents' => 500_000_000, 'stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::new()->inCart()->create(['lines' => [[$produit, 4]]]);

        self::assertSame(2_000_000_000, $order->getTotalInCents());
        self::assertTrue($this->workflow->can($order, 'checkout'));
    }

    public function testGardePayRefuseUnStockInsuffisant(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 3]]]);
        $produit->setStock(2);
        self::getContainer()->get('doctrine')->getManager()->flush();

        self::assertFalse($this->workflow->can($order, 'pay'));
        $codes = $this->codesBlocage($order);
        self::assertContains('product_out_of_stock', $codes, 'Le stock insuffisant doit bloquer le paiement.');
    }

    public function testGardePayAutoriseLeStockExact(): void
    {
        $produit = ProductFactory::createOne(['stock' => 3]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 3]]]);

        self::assertTrue($this->workflow->can($order, 'pay'), 'Un stock égal à la quantité suffit.');
    }

    public function testGardePayRefuseUnProduitDepublie(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $produit->setIsPublished(false);
        self::getContainer()->get('doctrine')->getManager()->flush();

        self::assertFalse($this->workflow->can($order, 'pay'));
        self::assertContains('product_unpublished', $this->codesBlocage($order));
    }

    public function testGardePayRefuseUnProduitSupprime(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->remove($produit);
        $em->flush();
        $em->clear();

        $order = $em->find(Order::class, $order->getId());
        self::assertNull($order->getItems()->first()->getProduct(), 'La FK doit passer à NULL à la suppression du produit.');
        self::assertFalse($this->workflow->can($order, 'pay'));
        self::assertContains('product_missing', $this->codesBlocage($order));
    }

    public function testToutesLesLignesSontControleesParLaGardePay(): void
    {
        $ok = ProductFactory::createOne(['stock' => 5]);
        $ko = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$ok, 1], [$ko, 2]]]);
        $ko->setStock(0);
        self::getContainer()->get('doctrine')->getManager()->flush();

        self::assertCount(1, $this->codesBlocage($order), 'Seule la ligne en rupture doit bloquer.');
    }

    public function testUneTransitionMetAJourUpdatedAt(): void
    {
        $order = $this->commande(OrderStatus::PendingPayment);
        $avant = $order->getUpdatedAt();
        usleep(1100);

        $this->workflow->apply($order, 'pay');

        self::assertGreaterThan($avant, $order->getUpdatedAt(), 'updatedAt doit être renouvelé par la transition.');
    }

    public function testLaFabriqueNePersisteJamaisDeCommandeCartParDefaut(): void
    {
        OrderFactory::createMany(3);
        OrderFactory::new()->paid()->create();

        $enCart = self::getContainer()->get('doctrine')->getManager()->getRepository(Order::class)->findBy(['status' => OrderStatus::Cart]);
        self::assertSame([], $enCart, 'Aucune commande en cart ne doit exister en base.');
    }

    /** @return list<string> */
    private function codesBlocage(Order $order): array
    {
        return array_map(static fn ($b) => $b->getCode(), iterator_to_array($this->workflow->buildTransitionBlockerList($order, 'pay')));
    }
}
