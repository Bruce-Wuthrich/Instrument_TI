<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Entity\Category;
use App\Entity\Product;
use App\Validator\CategoryDepth;
use App\Validator\CategoryDepthValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * Test unitaire de `CategoryDepthValidator` (objets en mémoire, sans base).
 *
 * @extends ConstraintValidatorTestCase<CategoryDepthValidator>
 */
final class CategoryDepthValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): CategoryDepthValidator
    {
        return new CategoryDepthValidator();
    }

    private function categorie(string $nom, ?Category $parent = null): Category
    {
        return new Category($nom, strtolower($nom), $parent);
    }

    /** Relie l'enfant à son parent des deux côtés (comme après un rechargement Doctrine). */
    private function relier(Category $parent, Category $enfant): void
    {
        $enfant->setParent($parent);
        $parent->getChildren()->add($enfant);
    }

    private function produit(Category $categorie): Product
    {
        $produit = new Product('Violon', 'Description', 10_000, $categorie, 1);
        $categorie->getProducts()->add($produit);

        return $produit;
    }

    public function testUneRacineSeuleEstValide(): void
    {
        $this->validator->validate($this->categorie('Violon'), new CategoryDepth());

        $this->assertNoViolation();
    }

    public function testUneSousCategorieValideEstAcceptee(): void
    {
        $racine = $this->categorie('Violon');
        $feuille = $this->categorie('Cordes');
        $this->relier($racine, $feuille);

        $this->validator->validate($feuille, new CategoryDepth());

        $this->assertNoViolation();
    }

    public function testAutoParenteEstRefusee(): void
    {
        $categorie = $this->categorie('Soi');
        $categorie->setParent($categorie);
        $contrainte = new CategoryDepth();

        $this->validator->validate($categorie, $contrainte);

        $this->buildViolation($contrainte->selfParentMessage)
            ->atPath('property.path.parent')
            ->assertRaised();
    }

    public function testParentDejaSousCategorieEstRefuse(): void
    {
        $racine = $this->categorie('Violon');
        $feuille = $this->categorie('Cordes');
        $this->relier($racine, $feuille);
        $petite = $this->categorie('Cordes en boyau', $feuille);
        $contrainte = new CategoryDepth();

        $this->validator->validate($petite, $contrainte);

        $this->buildViolation($contrainte->depthMessage)
            ->atPath('property.path.parent')
            ->assertRaised();
    }

    public function testRacineAyantDesEnfantsNePeutPasDevenirSousCategorie(): void
    {
        $autreRacine = $this->categorie('Violoncelle');
        $racine = $this->categorie('Violon');
        $this->relier($racine, $this->categorie('Cordes'));
        $racine->setParent($autreRacine);
        $contrainte = new CategoryDepth();

        $this->validator->validate($racine, $contrainte);

        $this->buildViolation($contrainte->hasChildrenMessage)
            ->atPath('property.path.parent')
            ->assertRaised();
    }

    public function testRacineSansEnfantPeutDevenirSousCategorie(): void
    {
        $autreRacine = $this->categorie('Violoncelle');
        $racine = $this->categorie('Violon');
        $racine->setParent($autreRacine);

        $this->validator->validate($racine, new CategoryDepth());

        $this->assertNoViolation();
    }

    public function testParentContenantDesProduitsEstRefuse(): void
    {
        $parent = $this->categorie('Violon');
        $this->produit($parent);
        $enfant = $this->categorie('Cordes', $parent);
        $contrainte = new CategoryDepth();

        $this->validator->validate($enfant, $contrainte);

        $this->buildViolation($contrainte->parentHasProductsMessage)
            ->atPath('property.path.parent')
            ->assertRaised();
    }

    public function testCategorieAvecEnfantsEtProduitsEstRefusee(): void
    {
        $racine = $this->categorie('Violon');
        $this->relier($racine, $this->categorie('Cordes'));
        $this->produit($racine);
        $contrainte = new CategoryDepth();

        $this->validator->validate($racine, $contrainte);

        $this->buildViolation($contrainte->productsAndChildrenMessage)
            ->atPath('property.path.products')
            ->assertRaised();
    }

    public function testLesViolationsSeCumulentPourUnParentSousCategorieAvecEnfants(): void
    {
        $racine = $this->categorie('Racine');
        $milieu = $this->categorie('Milieu');
        $this->relier($racine, $milieu);
        $objet = $this->categorie('Objet', $milieu);
        $this->relier($objet, $this->categorie('Petit-fils'));
        $contrainte = new CategoryDepth();

        $this->validator->validate($objet, $contrainte);

        $this->buildViolation($contrainte->depthMessage)->atPath('property.path.parent')
            ->buildNextViolation($contrainte->hasChildrenMessage)->atPath('property.path.parent')
            ->assertRaised();
    }

    public function testContrainteDeMauvaisTypeLeveUneException(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate($this->categorie('X'), new NotBlank());
    }

    public function testValeurQuiNEstPasUneCategorieLeveUneException(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('pas une catégorie', new CategoryDepth());
    }
}
