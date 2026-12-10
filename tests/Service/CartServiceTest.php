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
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CartServiceTest extends KernelTestCase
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

    private function modifier(Product $p, callable $fn): void
    {
        $fn($p);
        self::getContainer()->get('doctrine')->getManager()->flush();
    }

    public function testAjoutEtCumulDesQuantites(): void
    {
        $p = $this->produit();

        self::assertSame(2, $this->cart->add($p, 2), 'La quantité ajoutée doit être 2.');
        self::assertSame(1, $this->cart->add($p, 1));
        self::assertSame(3, $this->cart->getTotalQuantity(), 'Les ajouts doivent se cumuler.');
        self::assertSame([$p->getId()->toRfc4122() => 3], $this->session->get('cart'), 'La session doit contenir [uuid RFC4122 => int].');
    }

    public function testAjoutPlafonneAuStock(): void
    {
        $p = $this->produit(stock: 3);

        self::assertSame(3, $this->cart->add($p, 10), 'La quantité ajoutée doit être plafonnée au stock.');
        self::assertSame(0, $this->cart->add($p, 1), 'Le stock étant atteint, rien ne doit être ajouté.');
        self::assertSame(3, $this->cart->getTotalQuantity());
    }

    public function testAjoutDuResteDuStockSeulement(): void
    {
        $p = $this->produit(stock: 4);
        $this->cart->add($p, 3);

        self::assertSame(1, $this->cart->add($p, 5), 'Seul le reste du stock doit être ajouté.');
    }

    public function testStockZeroRefuse(): void
    {
        $p = $this->produit(stock: 0);

        self::assertSame(0, $this->cart->add($p, 1), 'Un produit sans stock ne doit pas être ajouté.');
        self::assertNull($this->session->get('cart'));
    }

    public function testProduitNonPublieRefuse(): void
    {
        $p = $this->produit(publie: false);

        self::assertSame(0, $this->cart->add($p, 1), 'Un produit non publié ne doit pas être ajouté.');
        self::assertSame([], $this->cart->getItems());
    }

    public function testQuantiteNulleOuNegativeRefusee(): void
    {
        $p = $this->produit();

        self::assertSame(0, $this->cart->add($p, 0));
        self::assertSame(0, $this->cart->add($p, -2));
        self::assertSame(0, $this->cart->getTotalQuantity());
    }

    public function testSetQuantityMetAJourEtPlafonne(): void
    {
        $p = $this->produit(stock: 4);
        $id = $p->getId()->toRfc4122();
        $this->cart->add($p, 1);

        self::assertSame(3, $this->cart->setQuantity($id, 3));
        self::assertSame(4, $this->cart->setQuantity($id, 99), 'La quantité doit être plafonnée au stock.');
        self::assertSame(4, $this->cart->getTotalQuantity());
    }

    public function testSetQuantityNegativeOuNulleSupprimeLaLigne(): void
    {
        $a = $this->produit();
        $b = $this->produit();
        $this->cart->add($a, 2);
        $this->cart->add($b, 2);

        self::assertSame(0, $this->cart->setQuantity($a->getId()->toRfc4122(), 0));
        self::assertSame(0, $this->cart->setQuantity($b->getId()->toRfc4122(), -3));
        self::assertSame([], $this->cart->getItems(), 'Les lignes à quantité ≤ 0 doivent être supprimées.');
    }

    public function testSetQuantitySurLigneInexistanteNAjouteRien(): void
    {
        $p = $this->produit();

        self::assertSame(0, $this->cart->setQuantity($p->getId()->toRfc4122(), 2), 'setQuantity ne doit pas créer de ligne.');
        self::assertSame(0, $this->cart->setQuantity('pas-un-uuid', 2));
        self::assertSame(0, $this->cart->getTotalQuantity());
    }

    public function testRemoveEtClear(): void
    {
        $a = $this->produit();
        $b = $this->produit();
        $this->cart->add($a, 1);
        $this->cart->add($b, 1);

        $this->cart->remove($a->getId()->toRfc4122());
        $this->cart->remove('invalide');
        self::assertCount(1, $this->cart->getItems());

        $this->cart->clear();
        self::assertSame([], $this->cart->getItems());
        self::assertFalse($this->session->has('cart'), 'La clé de session doit être supprimée après clear().');
    }

    public function testTotauxEnCentimesEntiers(): void
    {
        $a = $this->produit(prix: 1999, stock: 10);
        $b = $this->produit(prix: 1, stock: 10);
        $this->cart->add($a, 3);
        $this->cart->add($b, 7);

        $total = $this->cart->getTotalInCents();
        self::assertSame(3 * 1999 + 7, $total, 'Le total doit être exact, en centimes.');
        self::assertIsInt($total);
        self::assertIsInt($this->cart->getTotalQuantity());
        foreach ($this->cart->getItems() as $ligne) {
            self::assertIsInt($ligne->subtotalInCents, 'Le sous-total de ligne doit être un int.');
        }
        self::assertSame(10, $this->cart->getTotalQuantity());
    }

    public function testPanierVideTotauxANul(): void
    {
        self::assertSame(0, $this->cart->getTotalInCents());
        self::assertSame(0, $this->cart->getTotalQuantity());
        self::assertSame([], $this->cart->getItems());
    }

    public function testProduitDepublieEstRetireAvecNotice(): void
    {
        $p = $this->produit();
        $autre = $this->produit(prix: 500);
        $this->cart->add($p, 1);
        $this->cart->add($autre, 1);

        $this->modifier($p, static fn (Product $x) => $x->setIsPublished(false));

        $lignes = $this->cart->getItems();
        self::assertCount(1, $lignes, 'Le produit dépublié doit être retiré.');
        self::assertSame(500, $this->cart->getTotalInCents());
        self::assertCount(1, $this->cart->consumeNotices(), 'Une notice doit signaler le retrait.');
        self::assertSame([], $this->cart->consumeNotices(), 'Les notices doivent être consommées.');
        self::assertArrayNotHasKey($p->getId()->toRfc4122(), $this->session->get('cart'), 'La session doit être nettoyée.');
    }

    public function testProduitSupprimeEstRetire(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 1);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->remove($p);
        $em->flush();

        self::assertSame([], $this->cart->getItems());
        self::assertNotEmpty($this->cart->consumeNotices());
        self::assertFalse($this->session->has('cart'));
    }

    public function testProduitEpuiseEstRetireAvecNotice(): void
    {
        $p = $this->produit(stock: 5);
        $this->cart->add($p, 2);
        $this->modifier($p, static fn (Product $x) => $x->setStock(0));

        self::assertSame([], $this->cart->getItems());
        $notices = $this->cart->consumeNotices();
        self::assertCount(1, $notices);
        self::assertStringContainsString('épuisé', $notices[0]->trans(self::getContainer()->get('translator')));
    }

    public function testQuantiteReduiteAuStockApresAjout(): void
    {
        $p = $this->produit(stock: 5);
        $this->cart->add($p, 5);
        $this->modifier($p, static fn (Product $x) => $x->setStock(2));

        $lignes = $this->cart->getItems();
        self::assertSame(2, $lignes[0]->quantity, 'La quantité doit être réduite au stock.');
        self::assertCount(1, $this->cart->consumeNotices());
        self::assertSame([$p->getId()->toRfc4122() => 2], $this->session->get('cart'));
    }

    public function testSessionCorrompueEstIgnoree(): void
    {
        $p = $this->produit(prix: 1000);
        $ok = $p->getId()->toRfc4122();
        $this->session->set('cart', [
            'pas-un-uuid' => 2,
            Uuid::v7()->toRfc4122() => '3',
            Uuid::v7()->toRfc4122() => 1.5,
            Uuid::v7()->toRfc4122() => -1,
            Uuid::v7()->toRfc4122() => 0,
            12 => 2,
            $ok => 2,
        ]);

        $lignes = $this->cart->getItems();
        self::assertCount(1, $lignes, 'Seule l\'entrée valide doit subsister.');
        self::assertSame(2000, $this->cart->getTotalInCents());
    }

    public function testSessionNonTableauIgnoree(): void
    {
        $this->session->set('cart', 'corrompu');

        self::assertSame([], $this->cart->getItems());
        self::assertSame(0, $this->cart->getTotalQuantity());
    }

    public function testUuidInexistantEstRetire(): void
    {
        $this->session->set('cart', [Uuid::v7()->toRfc4122() => 2]);

        self::assertSame([], $this->cart->getItems());
        self::assertNotEmpty($this->cart->consumeNotices());
    }

    public function testLectureSansSessionPrecedenteNeDemarrePasLaSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $cart = new CartService($stack, self::getContainer()->get(\App\Repository\ProductRepository::class), new \App\I18n\CurrentLocale($stack));

        self::assertSame([], $cart->getItems());
        self::assertSame(0, $cart->getTotalQuantity());
        self::assertFalse($session->isStarted(), 'Lire un panier vide ne doit pas démarrer de session.');
    }

    public function testImagesChargeesEnUneRequeteSansN1(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            $this->cart->add(ProductFactory::createOne(['stock' => 5, 'imagesCount' => 2]), 1);
        }
        self::getContainer()->get('doctrine')->getManager()->clear();

        foreach ($this->cart->getItems() as $ligne) {
            $images = $ligne->product->getImages();
            self::assertInstanceOf(\Doctrine\ORM\PersistentCollection::class, $images);
            self::assertTrue(
                $images->isInitialized(),
                'Les images doivent être chargées par la requête groupée (pas de chargement paresseux par ligne).',
            );
        }
    }

    public function testEmpreinteDuPanierVideEstVide(): void
    {
        self::assertSame('', $this->cart->fingerprint(), 'Un panier vide doit avoir une empreinte vide.');
    }

    public function testEmpreinteStableQuelQueSoitLOrdreDAjout(): void
    {
        $a = $this->produit(1000);
        $b = $this->produit(2500);
        $this->cart->add($a, 1);
        $this->cart->add($b, 2);
        $ordreAB = $this->cart->fingerprint();

        $this->cart->clear();
        $this->cart->add($b, 2);
        $this->cart->add($a, 1);

        self::assertNotSame('', $ordreAB);
        self::assertSame($ordreAB, $this->cart->fingerprint(), 'L\'empreinte ne doit pas dépendre de l\'ordre des lignes.');
    }

    public function testEmpreinteChangeSiLaQuantiteChange(): void
    {
        $p = $this->produit();
        $this->cart->add($p, 1);
        $avant = $this->cart->fingerprint();

        $this->cart->add($p, 1);

        self::assertNotSame($avant, $this->cart->fingerprint(), 'Une quantité différente doit changer l\'empreinte.');
    }

    public function testEmpreinteChangeSiLePrixChange(): void
    {
        $p = $this->produit(1999);
        $this->cart->add($p, 1);
        $avant = $this->cart->fingerprint();

        $this->modifier($p, static fn (Product $x) => $x->setPriceInCents(2000));

        self::assertNotSame($avant, $this->cart->fingerprint(), 'Un prix différent (même d\'un centime) doit changer l\'empreinte.');
    }

    /** Produit publié avec une traduction espagnole, mis au panier puis dépublié pour provoquer un message de correction. */
    private function nomDansLeMessageApresDepublication(?string $langueRequete): string
    {
        $produit = ProductFactory::createOne(['name' => 'Violon baroque', 'stock' => 5, 'isPublished' => true]);
        $produit->addTranslation(new \App\Entity\ProductTranslation($produit, 'es', 'Violín barroco', 'Descripción'));
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->flush();
        $this->cart->add($produit, 1);
        $produit->setIsPublished(false);
        $em->flush();

        if (null !== $langueRequete) {
            self::getContainer()->get(RequestStack::class)->getCurrentRequest()->setLocale($langueRequete);
        }
        $this->cart->getItems();
        $messages = $this->cart->consumeNotices();
        self::assertCount(1, $messages);

        return $messages[0]->getParameters()['name'];
    }

    public function testLesMessagesDuPanierUtilisentLaLangueDeLaRequete(): void
    {
        self::assertSame('Violín barroco', $this->nomDansLeMessageApresDepublication('es'));
    }

    public function testLangueInconnueDeLaRequeteRetombeSurLeFrancais(): void
    {
        self::assertSame('Violon baroque', $this->nomDansLeMessageApresDepublication('de'));
    }

    public function testRequeteSansLangueExpliciteUtiliseLeFrancais(): void
    {
        self::assertSame('Violon baroque', $this->nomDansLeMessageApresDepublication(null));
    }
}
