<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Order;
use App\Entity\Product;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentStatus;
use App\Service\Payment\PaymentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Paiement d'une commande dont le délai est dépassé (ADR 0007) : refusé par la garde `pay`, sous verrou. */
final class PaymentProcessorExpirationTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function processeur(): PaymentProcessor
    {
        return self::getContainer()->get(PaymentProcessor::class);
    }

    /** @return array{status: string, reference: ?string, stock: int} */
    private function enBase(Order $order, Product $produit): array
    {
        $c = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        return [
            'status' => (string) $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'reference' => $c->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]) ?: null,
            'stock' => (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]),
        ];
    }

    public function testUnSuccesSurCommandeExpireeEstRefuseSansRienModifier(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-25 hours'), 'lines' => [[$produit, 3]]]);

        $resultat = $this->processeur()->process($order, 'succes');

        self::assertFalse($resultat->applied, 'Le paiement ne doit pas être appliqué.');
        self::assertTrue($resultat->expired, 'Le résultat doit indiquer que le délai est dépassé.');
        self::assertFalse($resultat->alreadyHandled);
        self::assertCount(1, $resultat->messages, 'Un seul message : le motif du délai dépassé.');
        $bd = $this->enBase($order, $produit);
        self::assertSame('pending_payment', $bd['status'], 'Le statut doit rester pending_payment (c\'est la tâche planifiée qui annule).');
        self::assertNull($bd['reference']);
        self::assertSame(10, $bd['stock'], 'Le stock ne doit pas être décrémenté.');
        self::assertEmailCount(0, message: 'Aucun email de confirmation pour un paiement refusé.');
    }

    public function testLeDelaiDepasseMasqueLesMessagesDeStock(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-25 hours'), 'lines' => [[$produit, 3]]]);
        $produit->setStock(1);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $resultat = $this->processeur()->process($order, 'succes');

        self::assertTrue($resultat->expired);
        self::assertCount(1, $resultat->messages, 'Le seul message est celui du délai, pas celui du stock insuffisant.');
    }

    public function testUnSuccesSurCommandeRecenteReussitEncore(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-23 hours'), 'lines' => [[$produit, 3]]]);

        $resultat = $this->processeur()->process($order, 'succes');

        self::assertTrue($resultat->applied);
        self::assertFalse($resultat->expired);
        self::assertSame(PaymentStatus::Succeeded, $resultat->status);
        self::assertSame(7, $this->enBase($order, $produit)['stock']);
        self::assertEmailCount(1);
    }

    public function testUnEchecDeLaPasserelleSurCommandeExpireeResteUnEchecSimple(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-25 hours'), 'lines' => [[$produit, 1]]]);

        $resultat = $this->processeur()->process($order, 'echec');

        self::assertFalse($resultat->applied);
        self::assertFalse($resultat->expired, 'Un refus de la passerelle n\'évalue pas la garde du délai.');
        self::assertSame('pending_payment', $this->enBase($order, $produit)['status']);
        self::assertEmailCount(0);
    }
}
