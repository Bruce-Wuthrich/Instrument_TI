<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Product;
use App\Factory\ProductFactory;
use App\Service\CartService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Cas limites de CartService complétant CartServiceTest (étape 12). */
final class CartServiceLimitesTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private CartService $cart;
    private Session $session;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $request = new Request();
        $request->setSession($this->session);
        self::getContainer()->get(RequestStack::class)->push($request);
        $this->cart = self::getContainer()->get(CartService::class);
    }

    private function produit(int $prix = 1999, int $stock = 5, bool $publie = true): Product
    {
        return ProductFactory::createOne(['priceInCents' => $prix, 'stock' => $stock, 'isPublished' => $publie]);
    }

    private function flush(): void
    {
        self::getContainer()->get('doctrine')->getManager()->flush();
    }

    public function testAjoutDUneQuantiteEnormeNeDebordePasEnFlottant(): void
    {
        $p = $this->produit(stock: 5);

        self::assertSame(5, $this->cart->add($p, PHP_INT_MAX), 'La quantité ajoutée doit être plafonnée au stock.');
        self::assertSame(0, $this->cart->add($p, PHP_INT_MAX), 'Un second ajout énorme ne doit rien ajouter.');
        self::assertSame(['cart' => [$p->getId()->toRfc4122() => 5]], ['cart' => $this->session->get('cart')]);
        self::assertIsInt($this->session->get('cart')[$p->getId()->toRfc4122()], 'La quantité en session doit rester un entier.');
    }

    public function testSetQuantityAvecUuidInvalideNeFaitRien(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 2);

        self::assertSame(0, $this->cart->setQuantity('pas-un-uuid', 3));
        self::assertSame(2, $this->cart->getTotalQuantity(), 'Le panier ne doit pas être modifié.');
    }

    public function testSetQuantitySurProduitDepublieRetireLaLigne(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 2);
        $p->setIsPublished(false);
        $this->flush();

        self::assertSame(0, $this->cart->setQuantity($p->getId()->toRfc4122(), 3), 'Un produit dépublié ne peut plus voir sa quantité modifiée.');
        self::assertFalse($this->session->has('cart'), 'La ligne doit être supprimée de la session.');
    }

    public function testSetQuantitySurProduitEpuiseRetireLaLigne(): void
    {
        $p = $this->produit(stock: 3);
        $this->cart->add($p, 2);
        $p->setStock(0);
        $this->flush();

        self::assertSame(0, $this->cart->setQuantity($p->getId()->toRfc4122(), 1));
        self::assertSame([], $this->cart->getItems());
    }

    public function testPlusieursProduitsSupprimesDonnentUnMessageGroupe(): void
    {
        $a = $this->produit();
        $b = $this->produit();
        $this->cart->add($a, 1);
        $this->cart->add($b, 1);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->remove($a);
        $em->remove($b);
        $em->flush();

        self::assertSame([], $this->cart->getItems());
        $notices = $this->cart->consumeNotices();
        self::assertCount(1, $notices, 'Un seul message groupé est attendu.');
        self::assertStringContainsString('2 articles n\'existent plus', $notices[0]->trans(self::getContainer()->get('translator')));
    }

    public function testNoticeNommeLeProduitDepublie(): void
    {
        $p = ProductFactory::createOne(['name' => 'Violon Stradivari', 'stock' => 3, 'isPublished' => true]);
        $this->cart->add($p, 1);
        $p->setIsPublished(false);
        $this->flush();

        $this->cart->getItems();
        $notices = $this->cart->consumeNotices();

        self::assertStringContainsString('Violon Stradivari', $notices[0]->trans(self::getContainer()->get('translator')));
        self::assertStringContainsString('n\'est plus disponible', $notices[0]->trans(self::getContainer()->get('translator')));
    }

    public function testLaCorrectionDeSessionNeRepeteJamaisLaNotice(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 1);
        $p->setIsPublished(false);
        $this->flush();

        $this->cart->getItems();
        $this->cart->consumeNotices();
        $this->cart->getItems();

        self::assertSame([], $this->cart->consumeNotices(), 'La session étant nettoyée, la notice ne doit pas réapparaître.');
    }

    public function testTotalMultiProduitsAuPlafondResteUnEntierExact(): void
    {
        $cher = $this->produit(500_000_000, 5);
        $autre = $this->produit(1, 3);
        $this->cart->add($cher, 5);
        $this->cart->add($autre, 3);

        $total = $this->cart->getTotalInCents();

        self::assertIsInt($total, 'Le total ne doit jamais être un flottant.');
        self::assertSame(2_500_000_003, $total, 'Total attendu : 5 × 500 000 000 + 3 × 1 centimes.');
    }

    public function testEmpreinteChangeQuandUnProduitEstDepublie(): void
    {
        $a = $this->produit();
        $b = $this->produit(500);
        $this->cart->add($a, 1);
        $this->cart->add($b, 1);
        $avant = $this->cart->fingerprint();

        $b->setIsPublished(false);
        $this->flush();

        self::assertNotSame($avant, $this->cart->fingerprint(), 'Le retrait d\'une ligne doit changer l\'empreinte.');
    }

    public function testEmpreinteChangeQuandLeStockRamenelaQuantite(): void
    {
        $p = $this->produit(stock: 5);
        $this->cart->add($p, 4);
        $avant = $this->cart->fingerprint();

        $p->setStock(2);
        $this->flush();

        self::assertNotSame($avant, $this->cart->fingerprint(), 'La réduction automatique de quantité doit changer l\'empreinte.');
    }

    public function testEmpreinteEstUnSha256Hexadecimal(): void
    {
        $this->cart->add($this->produit(), 1);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->cart->fingerprint());
    }

    public function testQuantitesFlottantesOuTexteEnSessionSontIgnorees(): void
    {
        $p = $this->produit();
        $q = $this->produit();
        $this->session->set('cart', [
            $p->getId()->toRfc4122() => 2.5,
            $q->getId()->toRfc4122() => '3',
        ]);

        self::assertSame([], $this->cart->getItems(), 'Seules les quantités entières sont acceptées.');
    }
}
