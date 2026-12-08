<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Product;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** `Product::blank()`, constructeur à catégorie facultative et verrou optimiste `version`. */
final class ProductBlankEtVersionTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return list<string> */
    private function chemins(object $objet): array
    {
        $chemins = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($objet) as $violation) {
            $chemins[] = $violation->getPropertyPath();
        }

        return $chemins;
    }

    public function testBlankCreeUnProduitVierge(): void
    {
        $produit = Product::blank();

        self::assertSame('', $produit->getName());
        self::assertSame('', $produit->getDescription());
        self::assertSame(0, $produit->getPriceInCents());
        self::assertSame(0, $produit->getStock());
        self::assertNull($produit->getCategory());
        self::assertSame(1, $produit->getVersion());
        self::assertCount(0, $produit->getImages());
    }

    public function testBlankEstInvalideSansCategorieNiNom(): void
    {
        $chemins = $this->chemins(Product::blank());

        self::assertContains('category', $chemins, 'La catégorie est obligatoire.');
        self::assertContains('name', $chemins);
        self::assertContains('description', $chemins);
        self::assertContains('priceInCents', $chemins, 'Un prix nul est refusé.');
    }

    public function testLeConstructeurAccepteUneCategorieNulleMaisLaValidationLaRefuse(): void
    {
        $produit = new Product('Violon', 'Description', 10_000, null, 2);

        self::assertNull($produit->getCategory());
        self::assertSame(['category'], $this->chemins($produit));
    }

    public function testLeConstructeurAvecCategorieResteValide(): void
    {
        $categorie = CategoryFactory::createOne(['parent' => CategoryFactory::createOne()]);

        $produit = new Product('Violon', 'Description', 10_000, $categorie, 2);

        self::assertSame($categorie, $produit->getCategory());
        self::assertSame([], $this->chemins($produit));
    }

    public function testLaVersionInitialeEstUnEnPersistance(): void
    {
        $produit = ProductFactory::createOne();

        self::assertSame(1, $produit->getVersion());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT version FROM product WHERE id = ?', [$produit->getId()->toBinary()]));
    }

    public function testLaVersionAugmenteAChaqueMiseAJour(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);

        $produit->setStock(4);
        $this->em()->flush();
        self::assertSame(2, $produit->getVersion(), 'Le premier UPDATE passe la version à 2.');

        $produit->setStock(3);
        $this->em()->flush();
        self::assertSame(3, $produit->getVersion());
        self::assertSame(3, (int) $this->em()->getConnection()->fetchOne('SELECT version FROM product WHERE id = ?', [$produit->getId()->toBinary()]));
    }

    public function testLaVersionNeBougePasSansModification(): void
    {
        $produit = ProductFactory::createOne();

        $this->em()->flush();

        self::assertSame(1, $produit->getVersion());
    }

    public function testDecreaseStockIncrementeLaVersion(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);

        $produit->decreaseStock(2);
        $this->em()->flush();

        self::assertSame(3, $produit->getStock());
        self::assertSame(2, $produit->getVersion());
    }
}
