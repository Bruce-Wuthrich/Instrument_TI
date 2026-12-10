<?php

declare(strict_types=1);

namespace App\Tests\Service\Checkout;

use App\Dto\Checkout\AddressData;
use App\Dto\Checkout\CheckoutData;
use App\Entity\ProductTranslation;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Service\CartService;
use App\Service\Checkout\OrderPlacer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** La commande enregistre la langue et archive le nom localisé (ADR 0006 § 7) ; nécessite le schéma des traductions. */
final class OrderPlacerLocaleTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function placer(string $langue): \App\Entity\Order
    {
        self::bootKernel();
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get(RequestStack::class)->push($request);

        $produit = ProductFactory::createOne(['name' => 'Violon baroque', 'priceInCents' => 100_000, 'stock' => 5, 'isPublished' => true]);
        $produit->addTranslation(new ProductTranslation($produit, 'nl', 'Barokviool', 'Beschrijving'));
        $produit->addTranslation(new ProductTranslation($produit, 'es', 'Violín barroco', 'Descripción'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $cart = self::getContainer()->get(CartService::class);
        $cart->add($produit, 1);

        $adresse = new AddressData();
        $adresse->firstName = 'Ada';
        $adresse->lastName = 'Lovelace';
        $adresse->street = '1 rue du Violon';
        $adresse->postalCode = '75001';
        $adresse->city = 'Paris';
        $adresse->countryCode = 'fr';
        $donnees = new CheckoutData();
        $donnees->shipping = $adresse;
        $donnees->billingSameAsShipping = true;
        $donnees->cartFingerprint = $cart->fingerprint();

        return self::getContainer()->get(OrderPlacer::class)->place(UserFactory::createOne(), $donnees, $langue);
    }

    public function testLaCommandeNeerlandaiseArchiveLeNomNeerlandais(): void
    {
        $order = $this->placer('nl');

        self::assertSame('nl', $order->getLocale());
        self::assertSame('Barokviool', $order->getItems()->first()->getProductName());
    }

    public function testLaCommandeEspagnoleArchiveLeNomEspagnolEtResteFigeeApresModificationDuProduit(): void
    {
        $order = $this->placer('es');
        $item = $order->getItems()->first();

        self::assertSame('es', $order->getLocale());
        self::assertSame('Violín barroco', $item->getProductName());
        self::assertSame(100_000, $item->getUnitPriceInCents());

        $produit = self::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Product::class)->findOneBy([]);
        $produit->setName('Autre nom');
        $produit->setPriceInCents(1);
        $produit->getTranslation('es')?->setName('Otro nombre');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $item = $em->find(\App\Entity\OrderItem::class, $item->getId());

        self::assertSame('Violín barroco', $item->getProductName(), 'L\'instantané doit rester figé dans la langue de la commande.');
        self::assertSame(100_000, $item->getUnitPriceInCents());
    }

    public function testLaCommandeFrancaiseArchiveLeNomFrancais(): void
    {
        $order = $this->placer('fr');

        self::assertSame('fr', $order->getLocale());
        self::assertSame('Violon baroque', $order->getItems()->first()->getProductName());
    }

    public function testUneLangueInconnueEstRefuseeSansCommande(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->placer('de');
    }
}
