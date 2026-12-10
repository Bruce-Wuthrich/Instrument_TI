<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use PHPUnit\Framework\TestCase;

/** Accesseurs localisés et repli sur le français (ADR 0006 § 5), sans base. */
final class TraductionCatalogueTest extends TestCase
{
    private function produit(): Product
    {
        $produit = new Product('Violon baroque', 'Description française', 100_000, null, 1);
        $produit->setProvenance('Crémone, Italie');

        return $produit;
    }

    public function testLeProduitSansTraductionRetombeSurLeFrancaisDansToutesLesLangues(): void
    {
        $produit = $this->produit();

        foreach (['fr', 'en', 'es', 'nl'] as $langue) {
            self::assertSame('Violon baroque', $produit->getLocalizedName($langue));
            self::assertSame('Description française', $produit->getLocalizedDescription($langue));
            self::assertSame('Crémone, Italie', $produit->getLocalizedProvenance($langue));
        }
    }

    public function testLeProduitTraduitRenvoieLaTraductionSeulementDansSaLangue(): void
    {
        $produit = $this->produit();
        $produit->addTranslation(new ProductTranslation($produit, 'en', 'Baroque violin', 'English description', 'Cremona, Italy'));

        self::assertSame('Baroque violin', $produit->getLocalizedName('en'));
        self::assertSame('English description', $produit->getLocalizedDescription('en'));
        self::assertSame('Cremona, Italy', $produit->getLocalizedProvenance('en'));
        self::assertSame('Violon baroque', $produit->getLocalizedName('fr'), 'Le français reste sur le produit.');
        self::assertSame('Violon baroque', $produit->getLocalizedName('es'), 'Pas de traduction espagnole : repli français.');
        self::assertSame('Violon baroque', $produit->getName(), 'getName() reste le nom français.');
    }

    public function testUneTraductionSansProvenanceRetombeSurLaProvenanceFrancaise(): void
    {
        $produit = $this->produit();
        $produit->addTranslation(new ProductTranslation($produit, 'nl', 'Barokviool', 'Nederlandse beschrijving'));

        self::assertSame('Barokviool', $produit->getLocalizedName('nl'));
        self::assertSame('Crémone, Italie', $produit->getLocalizedProvenance('nl'));
    }

    public function testAjouterUneTraductionDeLaMemeLangueLaRemplace(): void
    {
        $produit = $this->produit();
        $produit->addTranslation(new ProductTranslation($produit, 'en', 'First', 'D'));
        $produit->addTranslation(new ProductTranslation($produit, 'en', 'Second', 'D'));

        self::assertCount(1, $produit->getTranslations());
        self::assertSame('Second', $produit->getLocalizedName('en'));

        $produit->removeTranslation('en');
        self::assertNull($produit->getTranslation('en'));
        self::assertSame('Violon baroque', $produit->getLocalizedName('en'));
    }

    public function testLaCategorieRetombeSurLeFrancaisPourNomSlugEtDescription(): void
    {
        $categorie = new Category('Violons', 'violons');
        $categorie->setDescription('Tous nos violons');
        $categorie->addTranslation(new CategoryTranslation($categorie, 'en', 'Violins', 'violins-en'));

        self::assertSame('Violins', $categorie->getLocalizedName('en'));
        self::assertSame('violins-en', $categorie->getLocalizedSlug('en'));
        self::assertSame('Tous nos violons', $categorie->getLocalizedDescription('en'), 'Traduction sans description : repli français.');

        self::assertSame('Violons', $categorie->getLocalizedName('es'));
        self::assertSame('violons', $categorie->getLocalizedSlug('es'), 'Sans traduction, le slug français est le slug canonique.');
        self::assertSame('violons', $categorie->getLocalizedSlug('fr'));
    }

    public function testLaDescriptionTraduiteDeCategorieEstUtilisee(): void
    {
        $categorie = new Category('Violons', 'violons');
        $categorie->addTranslation(new CategoryTranslation($categorie, 'nl', 'Violen', 'violen', 'Al onze violen'));

        self::assertSame('Al onze violen', $categorie->getLocalizedDescription('nl'));
        self::assertNull($categorie->getLocalizedDescription('fr'));
    }
}
