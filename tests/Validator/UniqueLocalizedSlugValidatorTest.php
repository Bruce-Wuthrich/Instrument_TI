<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Entity\CategoryTranslation;
use App\Factory\CategoryFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Unicité croisée des slugs français et traduits (ADR 0006 § 6) ; nécessite le schéma des traductions. */
final class UniqueLocalizedSlugValidatorTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    /** @return list<string> chemins des violations */
    private function chemins(object $objet): array
    {
        $chemins = [];
        foreach ($this->validator->validate($objet) as $violation) {
            $chemins[] = $violation->getPropertyPath();
        }

        return $chemins;
    }

    public function testUnSlugTraduitEgalAuSlugFrancaisDUneAutreCategorieEstRefuse(): void
    {
        CategoryFactory::createOne(['name' => 'Violons', 'slug' => 'violons']);
        $autre = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes']);
        $autre->addTranslation(new CategoryTranslation($autre, 'en', 'Violins', 'violons'));

        self::assertContains('translations[en].slug', $this->chemins($autre));
    }

    public function testUnSlugTraduitEgalAuSlugFrancaisDeLaMemeCategorieEstPermis(): void
    {
        $categorie = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $categorie->addTranslation(new CategoryTranslation($categorie, 'en', 'Violin', 'violon'));

        self::assertSame([], $this->chemins($categorie));
    }

    public function testDeuxCategoriesNePartagentPasUnSlugDansLaMemeLangue(): void
    {
        $a = CategoryFactory::createOne(['name' => 'A', 'slug' => 'a']);
        $a->addTranslation(new CategoryTranslation($a, 'es', 'Violines', 'violines'));
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $b = CategoryFactory::createOne(['name' => 'B', 'slug' => 'b']);
        $b->addTranslation(new CategoryTranslation($b, 'es', 'Violines bis', 'violines'));

        self::assertContains('translations[es].slug', $this->chemins($b));
    }

    public function testUnSlugFrancaisNeDoitPasEtreLeSlugTraduitDUneAutreCategorie(): void
    {
        $a = CategoryFactory::createOne(['name' => 'A', 'slug' => 'a']);
        $a->addTranslation(new CategoryTranslation($a, 'nl', 'Violen', 'violen'));
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $b = CategoryFactory::createOne(['name' => 'B', 'slug' => 'violen']);

        self::assertContains('slug', $this->chemins($b));
    }

    public function testDesSlugsDistinctsSontValides(): void
    {
        $a = CategoryFactory::createOne(['name' => 'A', 'slug' => 'a']);
        $a->addTranslation(new CategoryTranslation($a, 'en', 'Violins', 'violins'));
        $b = CategoryFactory::createOne(['name' => 'B', 'slug' => 'b']);
        $b->addTranslation(new CategoryTranslation($b, 'en', 'Cellos', 'cellos'));

        self::assertSame([], $this->chemins($a));
        self::assertSame([], $this->chemins($b));
    }
}
