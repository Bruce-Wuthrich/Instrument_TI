<?php

declare(strict_types=1);

namespace App\Tests\Service\Checkout;

use App\Dto\Checkout\AddressData;
use App\Dto\Checkout\CheckoutData;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Service\CartService;
use App\Service\Checkout\CartChangedException;
use App\Service\Checkout\CheckoutSession;
use App\Service\Checkout\OrderBlockedException;
use App\Service\Checkout\OrderPlacer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Cas limites d'OrderPlacer complétant OrderPlacerTest (étape 12). */
final class OrderPlacerLimitesTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private CartService $cart;
    private OrderPlacer $placer;
    private Session $session;
    private EntityManagerInterface $em;
    private User $client;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $request = new Request();
        $request->setSession($this->session);
        self::getContainer()->get(RequestStack::class)->push($request);

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->cart = self::getContainer()->get(CartService::class);
        $this->placer = self::getContainer()->get(OrderPlacer::class);
        $this->client = UserFactory::createOne();
    }

    private function produit(int $prix = 1999, int $stock = 10): Product
    {
        return ProductFactory::createOne(['priceInCents' => $prix, 'stock' => $stock, 'isPublished' => true]);
    }

    private function donnees(): CheckoutData
    {
        $a = new AddressData();
        $a->firstName = 'Ada';
        $a->lastName = 'Lovelace';
        $a->street = '1 rue du Violon';
        $a->postalCode = '75001';
        $a->city = 'Paris';
        $a->countryCode = 'FR';
        $d = new CheckoutData();
        $d->shipping = $a;
        $d->billingSameAsShipping = true;
        $d->cartFingerprint = $this->cart->fingerprint();

        return $d;
    }

    private function nombreDeCommandes(): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(o) FROM '.Order::class.' o')->getSingleScalarResult();
    }

    public function testPrixModifieDepuisLAffichageLeveCartChangedEtNeCreeRien(): void
    {
        $p = $this->produit(1999);
        $this->cart->add($p, 1);
        $data = $this->donnees();
        $p->setPriceInCents(2999);
        $this->em->flush();

        try {
            $this->placer->place($this->client, $data);
            self::fail('Un changement de prix entre l\'affichage et la validation doit être refusé.');
        } catch (CartChangedException) {
            self::assertSame(0, $this->nombreDeCommandes(), 'Aucune commande ne doit être créée au mauvais prix.');
            self::assertSame(1, $this->cart->getTotalQuantity(), 'Le panier doit être conservé.');
        }
    }

    public function testProduitDepublieDepuisLAffichageLeveCartChangedAvecNotice(): void
    {
        $p = $this->produit();
        $autre = $this->produit();
        $this->cart->add($p, 1);
        $this->cart->add($autre, 1);
        $data = $this->donnees();
        $p->setIsPublished(false);
        $this->em->flush();

        try {
            $this->placer->place($this->client, $data);
            self::fail('CartChangedException attendue.');
        } catch (CartChangedException $e) {
            self::assertNotEmpty($e->notices, 'Le retrait du produit doit être expliqué.');
            self::assertSame(0, $this->nombreDeCommandes());
            self::assertSame(1, $this->cart->getTotalQuantity(), 'Seul le produit encore disponible reste dans le panier.');
        }
    }

    public function testProduitDepublieEtPanierDevenuVideLeveEmptyCart(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 1);
        $data = $this->donnees();
        $p->setIsPublished(false);
        $this->em->flush();

        $this->expectException(\App\Service\Checkout\EmptyCartException::class);
        $this->placer->place($this->client, $data);
    }

    public function testTotalAuDessusDe20MillionsLeveOrderBlockedSansRienCreerNiVider(): void
    {
        $p = $this->produit(500_000_000, 5);
        $this->cart->add($p, 5); // 2,5 milliards de centimes > 2 000 000 000
        $data = $this->donnees();

        try {
            $this->placer->place($this->client, $data);
            self::fail('OrderBlockedException attendue.');
        } catch (OrderBlockedException $e) {
            self::assertNotEmpty($e->messages);
            self::assertStringContainsString('20 000 000', str_replace(["\u{00A0}", "\u{202F}"], ' ', $e->messages[0]->trans(self::getContainer()->get('translator'))));
            self::assertSame(0, $this->nombreDeCommandes(), 'Aucune commande ne doit être persistée.');
            self::assertSame(5, $this->cart->getTotalQuantity(), 'Le panier doit être conservé.');
            self::assertNull(
                self::getContainer()->get(CheckoutSession::class)->findOrderId($data->cartFingerprint),
                'Aucune commande ne doit être mémorisée pour la double soumission.',
            );
        }
    }

    public function testSecondeValidationApresSuccesNeCreePasDeDoublon(): void
    {
        $this->cart->add($this->produit(), 1);
        $data = $this->donnees();
        $order = $this->placer->place($this->client, $data);

        self::assertSame(
            $order->getId()->toRfc4122(),
            self::getContainer()->get(CheckoutSession::class)->findOrderId($data->cartFingerprint),
            'La commande créée doit être mémorisée pour absorber la double soumission.',
        );
        $this->expectException(\App\Service\Checkout\EmptyCartException::class);
        $this->placer->place($this->client, $data);
    }

    public function testLeSnapshotUtiliseLePrixAuMomentDeLaCommandeEtLaCommandeEstAuClient(): void
    {
        $p = $this->produit(1999);
        $this->cart->add($p, 2);

        $order = $this->placer->place($this->client, $this->donnees());
        $p->setPriceInCents(9999);
        $this->em->flush();
        $this->em->clear();

        $rechargee = $this->em->find(Order::class, $order->getId());
        self::assertSame(3998, $rechargee->getTotalInCents());
        self::assertSame(1999, $rechargee->getItems()->first()->getUnitPriceInCents(), 'Le prix figé ne doit pas suivre le produit.');
        self::assertTrue($rechargee->getCustomer()->getId()->equals($this->client->getId()), 'La commande doit appartenir au client connecté.');
        self::assertSame(OrderStatus::PendingPayment, $rechargee->getStatus());
    }
}
