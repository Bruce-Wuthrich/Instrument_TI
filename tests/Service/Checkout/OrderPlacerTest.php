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
use App\Service\Checkout\EmptyCartException;
use App\Service\Checkout\OrderPlacer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderPlacerTest extends KernelTestCase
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

    private function produit(int $prix = 1999, int $stock = 10, array $extra = []): Product
    {
        return ProductFactory::createOne($extra + ['priceInCents' => $prix, 'stock' => $stock, 'isPublished' => true]);
    }

    private function adresse(string $ville = 'Paris', string $pays = 'FR'): AddressData
    {
        $a = new AddressData();
        $a->firstName = '  Ada ';
        $a->lastName = 'Lovelace';
        $a->street = '1 rue du Violon';
        $a->postalCode = '75001';
        $a->city = $ville;
        $a->countryCode = strtolower($pays);

        return $a;
    }

    private function donnees(?AddressData $facturation = null): CheckoutData
    {
        $d = new CheckoutData();
        $d->shipping = $this->adresse();
        $d->billingSameAsShipping = null === $facturation;
        if (null !== $facturation) {
            $d->billing = $facturation;
        }
        $d->cartFingerprint = $this->cart->fingerprint();

        return $d;
    }

    private function nombreDeCommandes(): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(o) FROM '.Order::class.' o')->getSingleScalarResult();
    }

    public function testCommandeCreeeEnAttenteDePaiementEtJamaisEnCart(): void
    {
        $this->cart->add($this->produit(), 1);

        $order = $this->placer->place($this->client, $this->donnees());
        $this->em->clear();

        self::assertSame(OrderStatus::PendingPayment, $order->getStatus());
        self::assertSame(1, $this->nombreDeCommandes());
        self::assertSame([], $this->em->getRepository(Order::class)->findBy(['status' => OrderStatus::Cart]), 'Aucune commande en cart ne doit être persistée.');
        self::assertSame(OrderStatus::PendingPayment, $this->em->find(Order::class, $order->getId())->getStatus());
    }

    public function testTotalEntierEgalALaSommeDesLignesEnCentimes(): void
    {
        $this->cart->add($this->produit(1999), 3);
        $this->cart->add($this->produit(1), 7);
        $this->cart->add($this->produit(10_001), 1);

        $order = $this->placer->place($this->client, $this->donnees());

        self::assertSame(3 * 1999 + 7 + 10_001, $order->getTotalInCents());
        self::assertIsInt($order->getTotalInCents());
        self::assertCount(3, $order->getItems());
        $somme = array_sum($order->getItems()->map(static fn ($i) => $i->getUnitPriceInCents() * $i->getQuantity())->toArray());
        self::assertSame($somme, $order->getTotalInCents());
    }

    public function testSnapshotsIntactsApresModificationDuProduit(): void
    {
        $produit = $this->produit(32_000, 10, ['name' => 'Violon d\'étude', 'imagesCount' => 1]);
        $image = $produit->getMainImage()?->getImageFilename();
        $this->cart->add($produit, 2);
        $order = $this->placer->place($this->client, $this->donnees());
        $id = $order->getId();

        $produit->setName('Violon rebaptisé')->setPriceInCents(99_900);
        $this->em->flush();
        $this->em->clear();

        $item = $this->em->find(Order::class, $id)->getItems()->first();
        self::assertSame('Violon d\'étude', $item->getProductName(), 'Le nom doit rester celui de l\'achat.');
        self::assertSame(32_000, $item->getUnitPriceInCents(), 'Le prix doit rester celui de l\'achat.');
        self::assertNotNull($image);
        self::assertNotNull($item->getProductImage());
        self::assertNotSame($image, $item->getProductImage(), 'La ligne pointe vers une copie archivée, pas vers le fichier du catalogue.');
        self::assertSame(pathinfo($image, \PATHINFO_EXTENSION), pathinfo($item->getProductImage(), \PATHINFO_EXTENSION));
        self::assertSame(64_000, $this->em->find(Order::class, $id)->getTotalInCents());
    }

    public function testAdressesCopieesEtNettoyees(): void
    {
        $this->cart->add($this->produit(), 1);
        $data = $this->donnees();
        $data->shipping->company = '   ';
        $data->shipping->phone = ' 0102030405 ';

        $order = $this->placer->place($this->client, $data);

        $liv = $order->getShippingAddress();
        self::assertSame('Ada', $liv->firstName, 'Les espaces doivent être retirés.');
        self::assertSame('FR', $liv->countryCode, 'Le code pays doit être en majuscules.');
        self::assertNull($liv->company, 'Un champ vide doit devenir null.');
        self::assertSame('0102030405', $liv->phone);
        self::assertSame('Paris', $liv->city);
    }

    public function testFacturationIdentiqueALaLivraisonSiCochee(): void
    {
        $this->cart->add($this->produit(), 1);

        $order = $this->placer->place($this->client, $this->donnees());

        self::assertEquals($order->getShippingAddress(), $order->getBillingAddress());
    }

    public function testFacturationDifferenteCopieeTelle(): void
    {
        $this->cart->add($this->produit(), 1);

        $order = $this->placer->place($this->client, $this->donnees($this->adresse('Lyon', 'US')));

        self::assertSame('Lyon', $order->getBillingAddress()->city);
        self::assertSame('US', $order->getBillingAddress()->countryCode, 'La facturation accepte tous les pays.');
        self::assertSame('Paris', $order->getShippingAddress()->city);
    }

    public function testPanierVideApresSucces(): void
    {
        $this->cart->add($this->produit(), 2);
        $data = $this->donnees();

        $order = $this->placer->place($this->client, $data);

        self::assertSame([], $this->cart->getItems(), 'Le panier doit être vidé après succès.');
        self::assertNull($this->session->get('cart'));
        self::assertSame($order->getId()->toRfc4122(), self::getContainer()->get(CheckoutSession::class)->findOrderId($data->cartFingerprint));
    }

    public function testStockInchangeParLePassageEnCaisse(): void
    {
        $produit = $this->produit(1999, 10);
        $this->cart->add($produit, 4);

        $this->placer->place($this->client, $this->donnees());
        $this->em->clear();

        self::assertSame(10, $this->em->find(Product::class, $produit->getId())->getStock(), 'Le stock ne change qu\'au paiement (étape 10).');
    }

    public function testPanierConserveEtAucuneCommandeSiExceptionDansLaTransaction(): void
    {
        $this->cart->add($this->produit(), 2);
        $workflowDefaillant = $this->createStub(WorkflowInterface::class);
        $workflowDefaillant->method('can')->willReturn(true);
        $workflowDefaillant->method('apply')->willThrowException(new \RuntimeException('panne simulée'));
        $placer = new OrderPlacer(
            $this->cart,
            self::getContainer()->get(CheckoutSession::class),
            self::getContainer()->get(\App\Service\Checkout\OrderImageArchiver::class),
            $this->em,
            self::getContainer()->get(ValidatorInterface::class),
            $workflowDefaillant,
            self::getContainer()->get(\App\Workflow\BlockerMessageFactory::class),
        );
        $data = $this->donnees();

        try {
            $placer->place($this->client, $data);
            self::fail('L\'exception de la transaction devait remonter.');
        } catch (\RuntimeException $e) {
            self::assertSame('panne simulée', $e->getMessage());
        }

        self::assertSame(0, $this->nombreDeCommandes(), 'Aucune commande ne doit subsister.');
        self::assertSame(2, $this->cart->getTotalQuantity(), 'Le panier doit rester intact.');
        self::assertNull(self::getContainer()->get(CheckoutSession::class)->findOrderId($data->cartFingerprint));
    }

    public function testPanierVideLeveEmptyCartException(): void
    {
        $this->expectException(EmptyCartException::class);

        $this->placer->place($this->client, $this->donnees());
    }

    public function testEmpreinteDifferenteLeveCartChangedException(): void
    {
        $this->cart->add($this->produit(), 1);
        $data = $this->donnees();
        $data->cartFingerprint = hash('sha256', 'autre');

        try {
            $this->placer->place($this->client, $data);
            self::fail('CartChangedException attendue.');
        } catch (CartChangedException) {
            self::assertSame(0, $this->nombreDeCommandes());
            self::assertSame(1, $this->cart->getTotalQuantity(), 'Le panier doit être conservé.');
        }
    }

    public function testQuantiteModifieeDepuisLAffichageLeveCartChangedException(): void
    {
        $produit = $this->produit();
        $this->cart->add($produit, 1);
        $data = $this->donnees();
        $this->cart->add($produit, 1);

        $this->expectException(CartChangedException::class);
        $this->placer->place($this->client, $data);
    }

    public function testStockBaisseDepuisLAffichageLeveCartChangedAvecNotice(): void
    {
        $produit = $this->produit(1999, 5, ['name' => 'Violon rare']);
        $this->cart->add($produit, 4);
        $data = $this->donnees();
        $produit->setStock(2);
        $this->em->flush();

        try {
            $this->placer->place($this->client, $data);
            self::fail('CartChangedException attendue.');
        } catch (CartChangedException $e) {
            self::assertNotEmpty($e->notices, 'Une notice de correction doit être fournie.');
            self::assertStringContainsString('Violon rare', $e->notices[0]->trans(self::getContainer()->get('translator')));
            self::assertSame(0, $this->nombreDeCommandes());
            self::assertSame(2, $this->cart->getTotalQuantity(), 'Le panier est corrigé mais conservé.');
        }
    }
}
