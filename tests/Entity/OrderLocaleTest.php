<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Embeddable\PostalAddress;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

/** Langue de la commande et instantané localisé (ADR 0006 § 7), sans base. */
final class OrderLocaleTest extends TestCase
{
    private function commande(?string $langue = null): Order
    {
        $adresse = new PostalAddress('Ada', 'Lovelace', '1 rue du Violon', '75001', 'Paris', 'FR');
        $client = new User('ada@test.fr', 'Ada', 'Lovelace');

        return null === $langue ? new Order($client, $adresse, $adresse) : new Order($client, $adresse, $adresse, $langue);
    }

    public function testLaLangueParDefautEstLeFrancais(): void
    {
        self::assertSame('fr', $this->commande()->getLocale());
    }

    public function testLaLangueEstFixeeAuConstructeur(): void
    {
        foreach (['fr', 'en', 'es', 'nl'] as $langue) {
            self::assertSame($langue, $this->commande($langue)->getLocale());
        }
    }

    public function testUneLangueNonPriseEnChargeEstRefusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->commande('de');
    }

    public function testAucunSetterDeLangue(): void
    {
        self::assertFalse(method_exists(Order::class, 'setLocale'));
    }

    public function testLInstantaneCopieLeNomDansLaLangueDeLaCommande(): void
    {
        $produit = new Product('Violon baroque', 'Description', 100_000, null, 3);
        $produit->addTranslation(new ProductTranslation($produit, 'es', 'Violín barroco', 'Descripción'));

        $espagnol = $this->commande('es');
        $ligneEs = OrderItem::snapshotOf($espagnol, $produit, 1, null);
        $francais = $this->commande('fr');
        $ligneFr = OrderItem::snapshotOf($francais, $produit, 1, null);
        $anglais = $this->commande('en');
        $ligneEn = OrderItem::snapshotOf($anglais, $produit, 1, null);

        self::assertSame('Violín barroco', $ligneEs->getProductName());
        self::assertSame('Violon baroque', $ligneFr->getProductName());
        self::assertSame('Violon baroque', $ligneEn->getProductName(), 'Pas de traduction anglaise : nom français archivé.');
        self::assertSame(100_000, $ligneEs->getUnitPriceInCents());
    }
}
