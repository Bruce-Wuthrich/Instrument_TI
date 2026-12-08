<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Admin\OrderTransitionException;
use App\Service\Admin\OrderTransitionHandler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Intégration de `OrderTransitionHandler` avec le vrai workflow `order_process` et la base. */
final class OrderTransitionHandlerTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function handler(): OrderTransitionHandler
    {
        return self::getContainer()->get(OrderTransitionHandler::class);
    }

    private function statutEnBase(Order $order): string
    {
        return (string) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    /** @return array<string, array{OrderStatus, string, string}> statut initial, transition, statut final */
    public static function transitionsValides(): array
    {
        return [
            'expédier une commande payée' => [OrderStatus::Paid, 'ship', 'shipped'],
            'rembourser une commande payée' => [OrderStatus::Paid, 'refund', 'refunded'],
            'rembourser une commande expédiée' => [OrderStatus::Shipped, 'refund', 'refunded'],
            'annuler une commande en attente' => [OrderStatus::PendingPayment, 'cancel', 'cancelled'],
        ];
    }

    #[DataProvider('transitionsValides')]
    public function testTransitionsAutoriseesPersistentLeNouveauStatut(OrderStatus $depart, string $transition, string $arrivee): void
    {
        $order = OrderFactory::createOne(['status' => $depart]);

        $message = $this->handler()->apply($order, $transition);

        self::assertSame($arrivee, $this->statutEnBase($order));
        self::assertSame(OrderTransitionHandler::TRANSITIONS[$transition], $message);
    }

    /** @return array<string, array{OrderStatus, string}> */
    public static function transitionsImpossibles(): array
    {
        return [
            'expédier une commande en attente' => [OrderStatus::PendingPayment, 'ship'],
            'rembourser une commande en attente' => [OrderStatus::PendingPayment, 'refund'],
            'annuler une commande payée' => [OrderStatus::Paid, 'cancel'],
            'annuler une commande expédiée' => [OrderStatus::Shipped, 'cancel'],
            'expédier une commande expédiée' => [OrderStatus::Shipped, 'ship'],
            'expédier une commande annulée' => [OrderStatus::Cancelled, 'ship'],
            'rembourser une commande annulée' => [OrderStatus::Cancelled, 'refund'],
            'expédier une commande remboursée' => [OrderStatus::Refunded, 'ship'],
            'rembourser une commande remboursée' => [OrderStatus::Refunded, 'refund'],
        ];
    }

    #[DataProvider('transitionsImpossibles')]
    public function testTransitionsImpossiblesLeventeUneExceptionEtLaissentLeStatut(OrderStatus $depart, string $transition): void
    {
        $order = OrderFactory::createOne(['status' => $depart]);

        try {
            $this->handler()->apply($order, $transition);
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertStringContainsString('Transition impossible', $e->getMessage());
            self::assertStringContainsString($depart->label(), $e->getMessage());
        }

        self::assertSame($depart->value, $this->statutEnBase($order), 'Le statut ne doit pas changer.');
        self::assertFalse($this->handler()->can($order, $transition));
    }

    /** @return array<string, array{string}> */
    public static function transitionsNonExposees(): array
    {
        return ['pay' => ['pay'], 'checkout' => ['checkout'], 'inconnue' => ['nimporte']];
    }

    #[DataProvider('transitionsNonExposees')]
    public function testTransitionsNonExposeesSontRefusees(string $transition): void
    {
        $order = OrderFactory::createOne();

        try {
            $this->handler()->apply($order, $transition);
            self::fail('Une OrderTransitionException était attendue.');
        } catch (OrderTransitionException $e) {
            self::assertSame('Cette transition n\'est pas disponible depuis le back-office.', $e->getMessage());
        }

        self::assertSame('pending_payment', $this->statutEnBase($order));
        self::assertFalse($this->handler()->can($order, $transition), '« '.$transition.' » ne doit jamais être proposée.');
    }

    public function testLeStatutReelEnBaseFaitFoiMemeSiLaCopieEnMemoireEstPerimee(): void
    {
        $order = OrderFactory::createOne(); // pending_payment en mémoire
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement("UPDATE orders SET status = 'paid' WHERE id = ?", [$order->getId()->toBinary()]);

        $this->expectException(OrderTransitionException::class);
        $this->expectExceptionMessage('actuellement « Payée »');

        $this->handler()->apply($order, 'cancel'); // autorisée sur la copie périmée, interdite sur l'état réel
    }

    public function testRembourserNeModifiePasLeStock(): void
    {
        $produit = ProductFactory::createOne(['stock' => 9]);
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid, 'lines' => [[$produit, 2]]]);
        $connexion = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $avant = (int) $connexion->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]);

        $this->handler()->apply($order, 'refund');

        self::assertSame($avant, (int) $connexion->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]));
    }

    public function testCanSuitLeWorkflow(): void
    {
        $payee = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        self::assertTrue($this->handler()->can($payee, 'ship'));
        self::assertTrue($this->handler()->can($payee, 'refund'));
        self::assertFalse($this->handler()->can($payee, 'cancel'));
    }
}
