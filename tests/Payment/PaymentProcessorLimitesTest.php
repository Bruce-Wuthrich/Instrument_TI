<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentStatus;
use App\Service\Payment\PaymentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Cas limites du PaymentProcessor complétant PaymentProcessorTest (étape 12). */
final class PaymentProcessorLimitesTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function processeur(): PaymentProcessor
    {
        return self::getContainer()->get(PaymentProcessor::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function stockEnBase(\App\Entity\Product $p): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT stock FROM product WHERE id = ?', [$p->getId()->toBinary()]);
    }

    private function statutEnBase(Order $o): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT status FROM orders WHERE id = ?', [$o->getId()->toBinary()]);
    }

    public function testLeDernierExemplaireNEstVenduQuAUneSeuleCommande(): void
    {
        $produit = ProductFactory::createOne(['stock' => 1, 'isPublished' => true]);
        $premiere = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $seconde = OrderFactory::createOne(['lines' => [[$produit, 1]]]);

        $r1 = $this->processeur()->process($premiere, 'succes');
        $r2 = $this->processeur()->process($seconde, 'succes');

        self::assertTrue($r1->applied);
        self::assertFalse($r2->applied, 'La seconde commande ne doit pas être encaissée : plus de stock.');
        self::assertFalse($r2->alreadyHandled);
        self::assertNotEmpty($r2->messages, 'Le motif du blocage doit être fourni.');
        self::assertSame('paid', $this->statutEnBase($premiere));
        self::assertSame('pending_payment', $this->statutEnBase($seconde));
        self::assertSame(0, $this->stockEnBase($produit), 'Le stock ne doit jamais devenir négatif.');
        self::assertEmailCount(1, message: 'Seule la commande encaissée déclenche un email.');
    }

    /** @return iterable<string, array{string}> */
    public static function statutsNonPayables(): iterable
    {
        yield 'payée' => ['paid'];
        yield 'expédiée' => ['shipped'];
        yield 'annulée' => ['cancelled'];
        yield 'remboursée' => ['refunded'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statutsNonPayables')]
    public function testSuccesSurCommandeHorsAttenteEstIgnoreSansEffetNiEmail(string $statut): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $factory = OrderFactory::new()->with(['lines' => [[$produit, 2]]]);
        $order = match ($statut) {
            'paid' => $factory->paid()->create(),
            'shipped' => $factory->shipped()->create(),
            'cancelled' => $factory->cancelled()->create(),
            'refunded' => $factory->refunded()->create(),
            default => throw new \InvalidArgumentException('Statut inattendu : '.$statut),
        };
        $stockAvant = $this->stockEnBase($produit);
        $reference = $order->getPaymentReference();

        $r = $this->processeur()->process($order, 'succes');

        self::assertTrue($r->alreadyHandled, 'Une commande hors attente est « déjà traitée ».');
        self::assertFalse($r->applied);
        self::assertSame($statut, $this->statutEnBase($order), 'Le statut ne doit pas changer.');
        self::assertSame($stockAvant, $this->stockEnBase($produit), 'Le stock ne doit pas bouger.');
        self::assertSame($reference, $order->getPaymentReference(), 'La référence de paiement ne doit pas être écrasée.');
        self::assertEmailCount(0);
    }

    public function testEchecSurCommandeAnnuleeSignaleDejaTraitee(): void
    {
        $order = OrderFactory::new()->cancelled()->create();

        $r = $this->processeur()->process($order, 'echec');

        self::assertSame(PaymentStatus::Failed, $r->status);
        self::assertTrue($r->alreadyHandled);
        self::assertSame(OrderStatus::Cancelled, $order->getStatus());
    }

    public function testDoubleAbandonNAnnuleQuUneFoisEtLeSecondEstDejaTraite(): void
    {
        $order = OrderFactory::createOne();

        $premier = $this->processeur()->process($order, 'abandon');
        $second = $this->processeur()->process($order, 'abandon');

        self::assertTrue($premier->applied);
        self::assertFalse($second->applied);
        self::assertTrue($second->alreadyHandled);
        self::assertSame('cancelled', $this->statutEnBase($order));
    }

    public function testProduitSupprimeAvantLePaiementBloqueSansExceptionNiEmail(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Violon retiré', 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $em = $this->em();
        $em->remove($produit);
        $em->flush();
        $em->clear();
        $order = $em->find(Order::class, $order->getId());

        $r = $this->processeur()->process($order, 'succes');

        self::assertFalse($r->applied);
        self::assertStringContainsString('Violon retiré', $r->messages[0]->trans(self::getContainer()->get('translator')), 'Le message doit citer le nom figé du snapshot.');
        self::assertSame('pending_payment', $this->statutEnBase($order));
        self::assertNull($em->getConnection()->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]), 'Aucune référence de paiement ne doit être enregistrée.');
        self::assertEmailCount(0);
    }

    public function testStockModifieParAilleursEstRelitSousVerrouAvantLaGarde(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 3]]]);
        // Un autre processus a vendu des exemplaires : la copie en mémoire (stock 5) est périmée.
        $this->em()->getConnection()->executeStatement('UPDATE product SET stock = 2, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $r = $this->processeur()->process($order, 'succes');

        self::assertFalse($r->applied, 'La garde doit voir le stock réel (2) et non la copie périmée (5).');
        self::assertSame(2, $this->stockEnBase($produit));
        self::assertSame('pending_payment', $this->statutEnBase($order));
    }

    public function testProduitDepublieEntreTempsPuisRepubliePeutEtrePaye(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $this->em()->getConnection()->executeStatement('UPDATE product SET is_published = 0, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);
        self::assertFalse($this->processeur()->process($order, 'succes')->applied);

        $this->em()->getConnection()->executeStatement('UPDATE product SET is_published = 1, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);
        $r = $this->processeur()->process($order, 'succes');

        self::assertTrue($r->applied, 'Une commande bloquée reste payable une fois la cause levée.');
        self::assertSame(4, $this->stockEnBase($produit));
        self::assertEmailCount(1);
    }
}
