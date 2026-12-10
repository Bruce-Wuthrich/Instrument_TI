<?php

declare(strict_types=1);

namespace App\Tests\Story;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\I18n\Locales;
use App\Story\AppStory;
use App\Story\CategoryStory;
use App\Story\ProductStory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Données de démo traduites (ADR 0006 § 9) : complétude, format et unicité des slugs (§ 6),
 * cohérence du fichier de données avec les stories, commandes multilingues.
 */
final class TraductionsDeDemoTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @return array{categories: array<string, array<string, array<string, string>>>, products: array<string, array<string, array<string, string>>>} */
    private static function donnees(): array
    {
        return require \dirname(__DIR__, 2).'/src/Story/data/catalogue_translations.php';
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return list<string> */
    private static function slugsFrancaisDeLArbre(): array
    {
        $slugs = [];
        foreach (CategoryStory::TREE as $racine => $donnees) {
            $slugs[] = $racine;
            array_push($slugs, ...array_keys($donnees['children']));
        }

        return $slugs;
    }

    public function testLeFichierCouvreExactementLesCategoriesDeLArbre(): void
    {
        $attendu = self::slugsFrancaisDeLArbre();
        self::assertCount(16, $attendu);
        $cles = array_keys(self::donnees()['categories']);

        self::assertSame([], array_values(array_diff($attendu, $cles)), 'Catégorie sans traduction dans le fichier.');
        self::assertSame([], array_values(array_diff($cles, $attendu)), 'Clé orpheline (catégorie inconnue) dans le fichier.');
    }

    public function testChaqueCategorieA3TraductionsCompletes(): void
    {
        foreach (self::donnees()['categories'] as $slugFr => $parLangue) {
            self::assertEqualsCanonicalizing(Locales::TRANSLATED, array_keys($parLangue), sprintf('Langues de « %s ».', $slugFr));
            foreach ($parLangue as $locale => $t) {
                self::assertEqualsCanonicalizing(['name', 'slug', 'description'], array_keys($t), sprintf('Champs de « %s » (%s).', $slugFr, $locale));
                self::assertNotSame('', trim($t['name']), sprintf('Nom vide : %s (%s).', $slugFr, $locale));
                self::assertLessThanOrEqual(100, mb_strlen($t['name']));
                self::assertNotSame('', trim($t['description']), sprintf('Description vide : %s (%s).', $slugFr, $locale));
            }
        }
    }

    public function testChaqueCategorieADeDescriptionFrancaise(): void
    {
        self::assertEqualsCanonicalizing(self::slugsFrancaisDeLArbre(), array_keys(CategoryStory::DESCRIPTIONS));
        foreach (CategoryStory::DESCRIPTIONS as $slug => $description) {
            self::assertNotSame('', trim($description), $slug);
        }
    }

    public function testLesSlugsTraduitsRespectentLeFormatEtLUnicite(): void
    {
        $slugsFrancais = self::slugsFrancaisDeLArbre();
        $parLangue = [];

        foreach (self::donnees()['categories'] as $slugFr => $traductions) {
            foreach ($traductions as $locale => $t) {
                $slug = $t['slug'];
                self::assertMatchesRegularExpression(self::SLUG_PATTERN, $slug, sprintf('Format du slug %s (%s).', $locale, $slugFr));
                self::assertLessThanOrEqual(120, \strlen($slug));
                // Unique par langue.
                self::assertArrayNotHasKey($slug, $parLangue[$locale] ?? [], sprintf('Slug « %s » en double en %s.', $slug, $locale));
                $parLangue[$locale][$slug] = $slugFr;
                // Règle UniqueLocalizedSlug : jamais égal au slug français d'une AUTRE catégorie.
                if ($slug !== $slugFr) {
                    self::assertNotContains($slug, $slugsFrancais, sprintf('Le slug %s « %s » (%s) est celui d\'une autre catégorie française.', $locale, $slug, $slugFr));
                }
            }
        }
    }

    public function testLeFichierCouvreExactementLesProduitsDeLaStory(): void
    {
        ProductStory::load();
        $noms = array_map(static fn (Product $p) => $p->getName(), $this->em()->getRepository(Product::class)->findAll());
        self::assertCount(52, $noms);
        $cles = array_keys(self::donnees()['products']);

        self::assertSame([], array_values(array_diff($noms, $cles)), 'Produit de démo sans traduction dans le fichier.');
        self::assertSame([], array_values(array_diff($cles, $noms)), 'Clé orpheline (produit inconnu) dans le fichier.');
    }

    public function testLesStoriesCreentLes3TraductionsCompletes(): void
    {
        ProductStory::load();
        $em = $this->em();

        $categories = $em->getRepository(Category::class)->findAll();
        self::assertCount(16, $categories);
        foreach ($categories as $category) {
            self::assertEqualsCanonicalizing(Locales::TRANSLATED, array_keys($category->getTranslations()->toArray()), $category->getSlug());
            self::assertNotSame('', trim((string) $category->getDescription()), sprintf('Description française vide : %s.', $category->getSlug()));
            foreach (Locales::TRANSLATED as $locale) {
                $t = $category->getTranslations()->get($locale);
                self::assertNotNull($t);
                self::assertNotSame('', $t->getName());
                self::assertNotSame('', $t->getSlug());
                self::assertSame($t->getSlug(), $category->getLocalizedSlug($locale));
            }
        }

        $produits = $em->getRepository(Product::class)->findAll();
        foreach ($produits as $produit) {
            self::assertEqualsCanonicalizing(Locales::TRANSLATED, array_keys($produit->getTranslations()->toArray()), $produit->getName());
            foreach (Locales::TRANSLATED as $locale) {
                $t = $produit->getTranslations()->get($locale);
                self::assertNotNull($t);
                self::assertNotSame('', trim($t->getName()), sprintf('%s (%s)', $produit->getName(), $locale));
                self::assertNotSame('', trim($t->getDescription()), sprintf('%s (%s)', $produit->getName(), $locale));
                // Provenance traduite si et seulement si le produit français en a une.
                self::assertSame(null !== $produit->getProvenance(), null !== $t->getProvenance(), sprintf('Provenance de « %s » (%s).', $produit->getName(), $locale));
            }
        }
    }

    public function testLesCommandesDeDemoSontMultilinguesEtFigeesDansLeurLangue(): void
    {
        AppStory::load();
        $commandes = $this->em()->getRepository(Order::class)->findAll();
        $locales = array_unique(array_map(static fn (Order $o) => $o->getLocale(), $commandes));

        foreach (['fr', 'en', 'es', 'nl'] as $locale) {
            self::assertContains($locale, $locales, sprintf('Aucune commande de démo en « %s ».', $locale));
        }

        foreach ($commandes as $commande) {
            foreach ($commande->getItems() as $ligne) {
                $produit = $ligne->getProduct();
                self::assertNotNull($produit);
                self::assertSame($produit->getLocalizedName($commande->getLocale()), $ligne->getProductName(), sprintf('Instantané en « %s ».', $commande->getLocale()));
            }
        }
    }
}
