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

final class CategoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function validator(): ValidatorInterface
    {
        return self::getContainer()->get(ValidatorInterface::class);
    }

    public function testUneRacineEtUneSousCategorieSontValides(): void
    {
        $racine = CategoryFactory::createOne();
        $enfant = CategoryFactory::createOne(['parent' => $racine]);

        self::assertCount(0, $this->validator()->validate($racine));
        self::assertCount(0, $this->validator()->validate($enfant));
    }

    public function testLaProfondeurEstLimiteeADeuxNiveaux(): void
    {
        $racine = CategoryFactory::createOne();
        $enfant = CategoryFactory::createOne(['parent' => $racine]);
        $petitEnfant = CategoryFactory::new(['parent' => $enfant])->withoutPersisting()->create();

        $violations = $this->validator()->validate($petitEnfant);

        self::assertCount(1, $violations, 'Un troisième niveau doit être refusé.');
        self::assertSame('parent', $violations[0]->getPropertyPath());
    }

    public function testUneCategorieNePeutPasEtreSonPropreParent(): void
    {
        $categorie = CategoryFactory::createOne();
        $categorie->setParent($categorie);

        $violations = $this->validator()->validate($categorie);

        self::assertGreaterThanOrEqual(1, count($violations), 'L\'auto-parenté doit être refusée.');
        self::assertSame('parent', $violations[0]->getPropertyPath());
    }

    public function testLeSlugDoitRespecterLeFormat(): void
    {
        $categorie = CategoryFactory::new(['slug' => 'Slug Invalide!'])->withoutPersisting()->create();

        self::assertCount(1, $this->validator()->validate($categorie));
    }

    public function testUneCategorieAvecProduitsNePeutPasDevenirParent(): void
    {
        $feuille = CategoryFactory::createOne();
        ProductFactory::createOne(['category' => $feuille]);
        $enfant = CategoryFactory::new(['parent' => $feuille])->withoutPersisting()->create();
        self::getContainer()->get(EntityManagerInterface::class)->refresh($feuille);

        $violations = $this->validator()->validate($enfant);

        self::assertGreaterThanOrEqual(1, count($violations), 'Une catégorie qui porte des produits ne peut pas avoir d\'enfant.');
    }
}
