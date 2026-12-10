<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Entity\ProductTranslation;
use App\Twig\CatalogueTranslationExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/** Filtres `localized_*` : la langue vient de `LocaleSwitcher`. */
final class CatalogueTranslationExtensionTest extends KernelTestCase
{
    private CatalogueTranslationExtension $extension;
    private LocaleSwitcher $switcher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->extension = self::getContainer()->get(CatalogueTranslationExtension::class);
        $this->switcher = self::getContainer()->get(LocaleSwitcher::class);
    }

    protected function tearDown(): void
    {
        $this->switcher->reset();
        parent::tearDown();
    }

    public function testLesFiltresSuiventLaLocaleCourante(): void
    {
        $produit = new Product('Violon', 'Desc fr', 10_000, null, 1);
        $produit->addTranslation(new ProductTranslation($produit, 'nl', 'Viool', 'Desc nl', 'Italië'));
        $categorie = new Category('Violons', 'violons');
        $categorie->addTranslation(new CategoryTranslation($categorie, 'nl', 'Violen', 'violen'));

        $this->switcher->setLocale('nl');
        self::assertSame('Viool', $this->extension->name($produit));
        self::assertSame('Desc nl', $this->extension->description($produit));
        self::assertSame('Italië', $this->extension->provenance($produit));
        self::assertSame('Violen', $this->extension->name($categorie));
        self::assertSame('violen', $this->extension->slug($categorie));

        $this->switcher->setLocale('es');
        self::assertSame('Violon', $this->extension->name($produit));
        self::assertSame('violons', $this->extension->slug($categorie));
    }

    public function testTexteAlternatifFrancaisPuisConstruitDansLesAutresLangues(): void
    {
        $produit = new Product('Violon', 'Desc', 10_000, null, 1);
        $produit->addTranslation(new ProductTranslation($produit, 'en', 'Violin', 'Desc'));
        $image = new ProductImage($produit, 0, 'Vue de face du violon');

        $this->switcher->setLocale('fr');
        self::assertSame('Vue de face du violon', $this->extension->imageAlt($image, $produit));
        self::assertSame('Photo : Violon', $this->extension->imageAlt(null, $produit), 'Sans texte saisi : clé de traduction, jamais le nom seul.');

        $this->switcher->setLocale('en');
        self::assertSame('Photo: Violin', $this->extension->imageAlt($image, $produit), 'Le texte saisi est en français : on construit la phrase à partir du nom traduit.');
    }
}
