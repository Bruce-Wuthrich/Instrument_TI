<?php

declare(strict_types=1);

namespace App\Tests\Service\Checkout;

use App\Dto\Checkout\AddressData;
use App\Dto\Checkout\CheckoutData;
use App\Entity\Order;
use App\Entity\Product;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Service\CartService;
use App\Service\Checkout\OrderBlockedException;
use App\Service\Checkout\OrderImageArchiver;
use App\Service\Checkout\OrderPlacer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Audit A2 : l'image d'une ligne de commande est une copie indépendante du catalogue (`public/uploads/orders/`). */
final class OrderImageArchiverTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private EntityManagerInterface $em;
    private CartService $cart;
    private OrderPlacer $placer;
    private string $produits;
    private string $commandes;

    protected function setUp(): void
    {
        self::bootKernel();
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get(RequestStack::class)->push($request);

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->cart = self::getContainer()->get(CartService::class);
        $this->placer = self::getContainer()->get(OrderPlacer::class);
        $this->produits = self::getContainer()->getParameter('app.product_uploads_dir');
        $this->commandes = self::getContainer()->getParameter('app.order_uploads_dir');
    }

    private function donnees(): CheckoutData
    {
        $adresse = new AddressData();
        $adresse->firstName = 'Jean';
        $adresse->lastName = 'Dupont';
        $adresse->street = '1 rue de la Paix';
        $adresse->postalCode = '75002';
        $adresse->city = 'Paris';
        $adresse->countryCode = 'FR';
        $donnees = new CheckoutData();
        $donnees->shipping = $adresse;
        $donnees->cartFingerprint = $this->cart->fingerprint();

        return $donnees;
    }

    /** @return list<string> */
    private function fichiersCommandes(): array
    {
        return is_dir($this->commandes) ? array_values(array_diff(scandir($this->commandes), ['.', '..'])) : [];
    }

    public function testLImagePrincipaleEstCopieeSousUnNouveauNom(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true, 'imagesCount' => 1]);
        $original = $produit->getMainImage()->getImageFilename();

        $copie = self::getContainer()->get(OrderImageArchiver::class)->archiveMainImage($produit);

        self::assertNotNull($copie);
        self::assertNotSame($original, $copie);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.(jpe?g|png|webp)$/', $copie);
        self::assertFileExists($this->commandes.'/'.$copie);
        self::assertFileEquals($this->produits.'/'.$original, $this->commandes.'/'.$copie, 'La copie doit être identique à l\'original.');
    }

    public function testDeuxCopiesDuMemeProduitOntDesNomsDifferents(): void
    {
        $produit = ProductFactory::createOne(['imagesCount' => 1]);
        $archiveur = self::getContainer()->get(OrderImageArchiver::class);

        self::assertNotSame($archiveur->archiveMainImage($produit), $archiveur->archiveMainImage($produit));
    }

    public function testProduitSansImageDonneNull(): void
    {
        $produit = ProductFactory::createOne(['imagesCount' => 0]);

        self::assertNull(self::getContainer()->get(OrderImageArchiver::class)->archiveMainImage($produit));
    }

    public function testFichierSourceAbsentDonneNull(): void
    {
        $produit = ProductFactory::createOne(['imagesCount' => 1]);
        (new Filesystem())->remove($this->produits.'/'.$produit->getMainImage()->getImageFilename());

        self::assertNull(self::getContainer()->get(OrderImageArchiver::class)->archiveMainImage($produit));
    }

    public function testLaCommandeGardeSonImageApresSuppressionDuProduit(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true, 'imagesCount' => 1]);
        $original = $produit->getMainImage()->getImageFilename();
        $client = UserFactory::createOne();
        $this->cart->add($produit, 1);

        $order = $this->placer->place($client, $this->donnees());
        $copie = $order->getItems()->first()->getProductImage();
        $idCommande = $order->getId();
        self::assertNotNull($copie);

        // Suppression du produit : Vich retire le fichier du catalogue, la ligne passe à product_id NULL.
        $this->em->remove($this->em->find(Product::class, $produit->getId()));
        $this->em->flush();
        $this->em->clear();

        self::assertFileDoesNotExist($this->produits.'/'.$original, 'Le fichier du catalogue a disparu avec le produit.');
        self::assertFileExists($this->commandes.'/'.$copie, 'La copie de la commande doit subsister.');
        $item = $this->em->find(Order::class, $idCommande)->getItems()->first();
        self::assertNull($item->getProduct());
        self::assertSame($copie, $item->getProductImage());
    }

    public function testUneTransactionEnEchecNeLaissePasDeCopieOrpheline(): void
    {
        // Total > 20 M€ : la garde `checkout` refuse, après la copie des images.
        $produit = ProductFactory::createOne(['stock' => 1000, 'isPublished' => true, 'imagesCount' => 1, 'priceInCents' => 500_000_000]);
        $client = UserFactory::createOne();
        $this->cart->add($produit, 5);
        $avant = $this->fichiersCommandes();

        try {
            $this->placer->place($client, $this->donnees());
            self::fail('La garde du total aurait dû refuser la commande.');
        } catch (OrderBlockedException) {
        }

        self::assertSame($avant, $this->fichiersCommandes(), 'Aucune copie orpheline ne doit rester.');
    }
}
