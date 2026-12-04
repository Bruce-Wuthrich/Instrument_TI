<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class ProductTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function violationsDe(object $objet): array
    {
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($objet);
        $chemins = [];
        foreach ($violations as $violation) {
            $chemins[] = $violation->getPropertyPath();
        }

        return $chemins;
    }

    public function testUnProduitDeFactoryEstValide(): void
    {
        self::assertSame([], $this->violationsDe(ProductFactory::createOne()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('prixInvalides')]
    public function testLePrixDoitEtreStrictementPositif(int $prix): void
    {
        $produit = ProductFactory::new(['priceInCents' => $prix])->withoutPersisting()->create();

        self::assertContains('priceInCents', $this->violationsDe($produit), sprintf('Le prix %d doit être refusé.', $prix));
    }

    /** @return iterable<string, array{int}> */
    public static function prixInvalides(): iterable
    {
        yield 'zéro' => [0];
        yield 'négatif' => [-100];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('prixPlafonnes')]
    public function testLePrixEstPlafonneACinqMillionsDEuros(int $prix, bool $valide): void
    {
        $produit = ProductFactory::new(['priceInCents' => $prix])->withoutPersisting()->create();

        $violations = $this->violationsDe($produit);
        $valide
            ? self::assertNotContains('priceInCents', $violations, 'Le plafond exact est accepté.')
            : self::assertContains('priceInCents', $violations, 'Au-delà de 5 000 000 € le prix est refusé.');
    }

    /** @return iterable<string, array{int, bool}> */
    public static function prixPlafonnes(): iterable
    {
        yield 'plafond exact' => [\App\Entity\Product::MAX_PRICE_IN_CENTS, true];
        yield 'plafond + 1 centime' => [\App\Entity\Product::MAX_PRICE_IN_CENTS + 1, false];
    }

    public function testLeStockNePeutPasEtreNegatif(): void
    {
        $produit = ProductFactory::new(['stock' => -1])->withoutPersisting()->create();

        self::assertContains('stock', $this->violationsDe($produit));
    }

    public function testLeStockNulEstAccepte(): void
    {
        $produit = ProductFactory::new(['stock' => 0])->withoutPersisting()->create();

        self::assertNotContains('stock', $this->violationsDe($produit));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anneesInvalides')]
    public function testLAnneeDeFabricationHorsPlageEstRefusee(int $annee): void
    {
        $produit = ProductFactory::new(['yearMade' => $annee])->withoutPersisting()->create();

        self::assertContains('yearMade', $this->violationsDe($produit), sprintf('L\'année %d doit être refusée.', $annee));
    }

    /** @return iterable<string, array{int}> */
    public static function anneesInvalides(): iterable
    {
        yield 'avant 1500' => [1499];
        yield 'dans le futur' => [(int) date('Y') + 1];
    }

    public function testLAnneeDeFabricationValideEstAcceptee(): void
    {
        $produit = ProductFactory::new(['yearMade' => 1742])->withoutPersisting()->create();

        self::assertNotContains('yearMade', $this->violationsDe($produit));
    }

    public function testLeNomEtLaDescriptionSontObligatoires(): void
    {
        $produit = ProductFactory::new(['name' => '', 'description' => ''])->withoutPersisting()->create();

        $chemins = $this->violationsDe($produit);
        self::assertContains('name', $chemins);
        self::assertContains('description', $chemins);
    }

    public function testUnProduitNePeutPasEtreDansUneCategorieRacine(): void
    {
        $racine = CategoryFactory::createOne();
        CategoryFactory::createOne(['parent' => $racine]);
        // Recharge la racine depuis la base pour que sa collection d'enfants soit à jour.
        self::getContainer()->get(EntityManagerInterface::class)->refresh($racine);

        $produit = ProductFactory::new(['category' => $racine])->withoutPersisting()->create();

        self::assertContains('category', $this->violationsDe($produit), 'Une catégorie qui a des enfants n\'accepte pas de produit.');
    }

    public function testUnProduitDansUneSousCategorieEstAccepte(): void
    {
        $racine = CategoryFactory::createOne();
        $feuille = CategoryFactory::createOne(['parent' => $racine]);

        $produit = ProductFactory::new(['category' => $feuille])->withoutPersisting()->create();

        self::assertNotContains('category', $this->violationsDe($produit));
    }

    public function testLImagePrincipaleEstCelleDePositionLaPlusBasse(): void
    {
        $produit = ProductFactory::createOne(['imagesCount' => 3]);

        $principale = $produit->getMainImage();
        self::assertNotNull($principale);
        self::assertSame(0, $principale->getPosition());
        self::assertCount(3, $produit->getImages());
    }

    public function testSansImageLImagePrincipaleEstNulle(): void
    {
        self::assertNull(ProductFactory::createOne(['imagesCount' => 0])->getMainImage());
    }

    public function testNeDepassePasDixImages(): void
    {
        $produit = ProductFactory::new(['imagesCount' => 11])->withoutPersisting()->create();

        self::assertContains('images', $this->violationsDe($produit));
    }
}
