<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentResult;
use App\Payment\PaymentStatus;
use App\Service\Payment\PaymentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class PaymentProcessorTest extends KernelTestCase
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

    /** Relit l'état réel en base, indépendamment de l'identity map. */
    private function enBase(Order $order, Product $produit): array
    {
        $c = $this->em()->getConnection();

        return [
            'status' => $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'reference' => $c->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'paidAt' => $c->fetchOne('SELECT paid_at FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'stock' => (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]),
        ];
    }

    /** @return array{Order, Product} */
    private function commande(int $stock = 10, int $quantite = 3): array
    {
        $produit = ProductFactory::createOne(['stock' => $stock, 'isPublished' => true, 'priceInCents' => 1999]);
        $order = OrderFactory::createOne(['lines' => [[$produit, $quantite]]]);

        return [$order, $produit];
    }

    public function testSuccesComplet(): void
    {
        [$order, $produit] = $this->commande(10, 3);

        $r = $this->processeur()->process($order, 'succes');

        self::assertTrue($r->applied);
        self::assertFalse($r->alreadyHandled);
        self::assertSame(PaymentStatus::Succeeded, $r->status);
        $bd = $this->enBase($order, $produit);
        self::assertSame('paid', $bd['status'], 'La commande doit être payée en base.');
        self::assertMatchesRegularExpression('/^FAKE-[0-9A-F]{16}$/', (string) $bd['reference']);
        self::assertNotNull($bd['paidAt'], 'paidAt doit être posé.');
        self::assertSame(7, $bd['stock'], 'Le stock doit passer de 10 à 7.');
        self::assertEmailCount(1, message: 'Un seul email de confirmation doit partir après le commit.');
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'to', $order->getCustomer()->getEmail());
        self::assertEmailHtmlBodyContains($email, $order->getId()->toRfc4122());
    }

    public function testSuccesDecrementeChaqueLigne(): void
    {
        $a = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $b = ProductFactory::createOne(['stock' => 2, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$a, 5], [$b, 1]]]);

        $this->processeur()->process($order, 'succes');

        self::assertSame(0, $this->enBase($order, $a)['stock']);
        self::assertSame(1, $this->enBase($order, $b)['stock']);
    }

    public function testStockInsuffisantAuPaiementBloqueTout(): void
    {
        [$order, $produit] = $this->commande(10, 3);
        $this->em()->getConnection()->executeStatement('UPDATE product SET stock = 2 WHERE id = ?', [$produit->getId()->toBinary()]);

        $r = $this->processeur()->process($order, 'succes');

        self::assertFalse($r->applied);
        self::assertNotEmpty($r->messages, 'Les messages des gardes doivent être restitués.');
        $bd = $this->enBase($order, $produit);
        self::assertSame('pending_payment', $bd['status']);
        self::assertNull($bd['reference'], 'Aucune référence ne doit être enregistrée.');
        self::assertNull($bd['paidAt']);
        self::assertSame(2, $bd['stock'], 'Le stock ne doit pas bouger.');
        self::assertEmailCount(0, message: 'Aucun email si le paiement est bloqué.');
    }

    public function testProduitDepublieAuPaiementBloque(): void
    {
        [$order, $produit] = $this->commande(10, 1);
        $this->em()->getConnection()->executeStatement('UPDATE product SET is_published = 0 WHERE id = ?', [$produit->getId()->toBinary()]);

        $r = $this->processeur()->process($order, 'succes');

        self::assertFalse($r->applied);
        $bd = $this->enBase($order, $produit);
        self::assertSame('pending_payment', $bd['status']);
        self::assertSame(10, $bd['stock']);
        self::assertEmailCount(0);
    }

    public function testEchecNeChangeRien(): void
    {
        [$order, $produit] = $this->commande();

        $r = $this->processeur()->process($order, 'echec');

        self::assertSame(PaymentStatus::Failed, $r->status);
        self::assertFalse($r->applied);
        self::assertFalse($r->alreadyHandled);
        self::assertSame(['Paiement refusé : fonds insuffisants.'], array_map(static fn ($m) => $m->trans(self::getContainer()->get('translator')), $r->messages));
        $bd = $this->enBase($order, $produit);
        self::assertSame('pending_payment', $bd['status']);
        self::assertNull($bd['reference']);
        self::assertSame(10, $bd['stock']);
        self::assertEmailCount(0);
    }

    public function testAbandonAnnuleLaCommandeSansToucherAuStock(): void
    {
        [$order, $produit] = $this->commande();

        $r = $this->processeur()->process($order, 'abandon');

        self::assertSame(PaymentStatus::Cancelled, $r->status);
        self::assertTrue($r->applied);
        $bd = $this->enBase($order, $produit);
        self::assertSame('cancelled', $bd['status']);
        self::assertSame(10, $bd['stock']);
        self::assertEmailCount(0);
    }

    public function testIdempotenceDuSucces(): void
    {
        [$order, $produit] = $this->commande(10, 3);
        $this->processeur()->process($order, 'succes');
        $reference = $this->enBase($order, $produit)['reference'];

        $r = $this->processeur()->process($order, 'succes');

        self::assertFalse($r->applied);
        self::assertTrue($r->alreadyHandled, 'La seconde tentative doit être signalée comme déjà traitée.');
        $bd = $this->enBase($order, $produit);
        self::assertSame(7, $bd['stock'], 'Pas de double décrément.');
        self::assertSame($reference, $bd['reference'], 'La référence ne doit pas être écrasée.');
        self::assertEmailCount(1, message: 'Pas de second email.');
    }

    public function testSuccesApresAbandonSansEffet(): void
    {
        [$order, $produit] = $this->commande();
        $this->processeur()->process($order, 'abandon');

        $r = $this->processeur()->process($order, 'succes');

        self::assertTrue($r->alreadyHandled);
        self::assertSame('cancelled', $this->enBase($order, $produit)['status']);
        self::assertSame(10, $this->enBase($order, $produit)['stock']);
        self::assertEmailCount(0);
    }

    public function testAbandonApresPaiementSansEffet(): void
    {
        [$order, $produit] = $this->commande();
        $this->processeur()->process($order, 'succes');

        $r = $this->processeur()->process($order, 'abandon');

        self::assertTrue($r->alreadyHandled);
        self::assertSame('paid', $this->enBase($order, $produit)['status']);
    }

    public function testEchecSurCommandeDejaPayeeSignaleDejaTraitee(): void
    {
        $order = OrderFactory::new()->paid()->create();

        $r = $this->processeur()->process($order, 'echec');

        self::assertTrue($r->alreadyHandled);
        self::assertSame(OrderStatus::Paid, $order->getStatus());
    }

    public function testRollbackSiExceptionDansLaTransactionAucunEmailNiEffet(): void
    {
        [$order, $produit] = $this->commande(10, 3);
        $orderId = $order->getId();
        $produitId = $produit->getId();
        // Écouteur de faible priorité, exécuté après OrderPaidSubscriber (stock + email mémorisé).
        self::getContainer()->get('event_dispatcher')->addListener(
            'workflow.order_process.completed.pay',
            static function (CompletedEvent $e): void {
                throw new \RuntimeException('Panne simulée dans la transaction.');
            },
            -1000,
        );

        try {
            $this->processeur()->process($order, 'succes');
            self::fail('L\'exception de la transaction doit remonter.');
        } catch (\RuntimeException $e) {
            self::assertSame('Panne simulée dans la transaction.', $e->getMessage());
        }

        $c = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame('pending_payment', $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$orderId->toBinary()]), 'Le statut doit être restauré par le rollback.');
        self::assertNull($c->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$orderId->toBinary()]));
        self::assertSame(10, (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produitId->toBinary()]), 'Le stock doit être restauré.');
        self::assertEmailCount(0, message: 'Aucun email ne doit partir après un rollback.');

        // B1 : la file mémorisée est vidée, un envoi ultérieur n'expédie donc pas la commande annulée.
        self::getContainer()->get(\App\Service\Payment\OrderConfirmationMailer::class)->sendPending();
        self::assertEmailCount(0, message: 'Le mailer ne doit rien garder en mémoire après l\'exception.');
    }

    public function testLeMailerEstReinitialisableEtVideSaFile(): void
    {
        [$order] = $this->commande(10, 1);
        $mailer = self::getContainer()->get(\App\Service\Payment\OrderConfirmationMailer::class);

        self::assertInstanceOf(\Symfony\Contracts\Service\ResetInterface::class, $mailer);
        $mailer->remember($order);
        $mailer->reset();
        $mailer->sendPending();

        self::assertEmailCount(0);
    }

    public function testPasserelleSubstitueeEstUtilisee(): void
    {
        [$order, $produit] = $this->commande(10, 1);
        $fausse = new class implements PaymentGatewayInterface {
            public function initiate(Order $order): string
            {
                return '/x';
            }

            public function confirm(Order $order, string $issue): PaymentResult
            {
                return PaymentResult::success('TEST-REF-1');
            }
        };
        $base = self::getContainer()->get(PaymentProcessor::class);
        $processeur = new PaymentProcessor(
            $fausse,
            $this->em(),
            self::getContainer()->get('state_machine.order_process'),
            (new \ReflectionProperty($base, 'confirmationMailer'))->getValue($base),
            self::getContainer()->get(\App\Workflow\BlockerMessageFactory::class),
        );

        $processeur->process($order, 'peu importe');

        self::assertSame('TEST-REF-1', $this->enBase($order, $produit)['reference'], 'La référence de la passerelle doit être conservée.');
        self::assertEmailCount(1);
    }
}
