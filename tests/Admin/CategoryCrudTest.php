<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Category;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;

/** CRUD des catégories du back-office : arbre à 2 niveaux, suppression protégée, unicité du slug. */
final class CategoryCrudTest extends AbstractAdminTestCase
{
    private function parentEnBase(Category $categorie): ?string
    {
        $parent = $this->sql('SELECT parent_id FROM category WHERE id = ?', [$categorie->getId()->toBinary()]);

        return false === $parent || null === $parent ? null : \Symfony\Component\Uid\Uuid::fromBinary($parent)->toRfc4122();
    }

    private function existe(Category $categorie): bool
    {
        return 1 === (int) $this->sql('SELECT COUNT(*) FROM category WHERE id = ?', [$categorie->getId()->toBinary()]);
    }

    public function testCreationDUneRacine(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', ['name' => 'Archets', 'slug' => 'archets', 'position' => '4']);

        self::assertResponseRedirects();
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT name, slug, parent_id, position FROM category');
        self::assertSame('Archets', $ligne['name']);
        self::assertSame('archets', $ligne['slug']);
        self::assertNull($ligne['parent_id']);
        self::assertSame(4, (int) $ligne['position']);
    }

    public function testCreationDUneSousCategorie(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', ['name' => 'Cordes', 'slug' => 'cordes', 'parent' => $this->uuid($racine)]);

        self::assertResponseRedirects();
        $enfant = $this->em()->getRepository(Category::class)->findOneBy(['slug' => 'cordes']);
        self::assertNotNull($enfant);
        self::assertSame($this->uuid($racine), $this->parentEnBase($enfant));
    }

    public function testCreationVideAfficheLesErreursSansErreur500(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', ['name' => '', 'slug' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le nom de la catégorie est obligatoire.');
        self::assertSelectorTextContains('body', 'Le slug est obligatoire.');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM category'));
    }

    public function testSlugDejaUtiliseEstRefuse(): void
    {
        CategoryFactory::createOne(['name' => 'Existante', 'slug' => 'doublon']);
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', ['name' => 'Autre', 'slug' => 'doublon']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Ce slug est déjà utilisé par une autre catégorie.');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM category'));
    }

    public function testSlugAuMauvaisFormatEstRefuse(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', ['name' => 'Autre', 'slug' => 'Pas Valide!']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM category'));
    }

    public function testEditionSansChangerLeSlugResteValide(): void
    {
        $categorie = CategoryFactory::createOne(['name' => 'Ancien', 'slug' => 'ancien']);
        $page = $this->client->request('GET', '/admin/category/'.$this->uuid($categorie).'/edit');

        $this->soumettre($page, 'Category', ['name' => 'Nouveau nom']);

        self::assertResponseRedirects();
        self::assertSame('Nouveau nom', $this->sql('SELECT name FROM category WHERE id = ?', [$categorie->getId()->toBinary()]));
    }

    public function testParentNePeutPasEtreLaCategorieElleMeme(): void
    {
        $categorie = CategoryFactory::createOne(['name' => 'Seule', 'slug' => 'seule']);
        $crawler = $this->client->request('GET', '/admin/category/'.$this->uuid($categorie).'/edit');

        $options = $crawler->filter('select[name="Category[parent]"] option')->extract(['value']);
        self::assertNotContains($this->uuid($categorie), $options, 'La catégorie éditée ne doit pas être proposée comme parent.');

        $this->soumettre($crawler, 'Category', ['parent' => $this->uuid($categorie)]);

        self::assertResponseStatusCodeSame(422, 'Choisir soi-même comme parent est refusé.');
        self::assertNull($this->parentEnBase($categorie));
    }

    public function testParentDejaSousCategorieEstRefuse(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $feuille = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes', 'parent' => $racine]);
        $nouvelle = CategoryFactory::createOne(['name' => 'Boyau', 'slug' => 'boyau']);
        $crawler = $this->client->request('GET', '/admin/category/'.$this->uuid($nouvelle).'/edit');

        $options = $crawler->filter('select[name="Category[parent]"] option')->extract(['value']);
        self::assertNotContains($this->uuid($feuille), $options, 'Une sous-catégorie ne doit pas être proposée comme parent.');
        self::assertContains($this->uuid($racine), $options);

        $this->soumettre($crawler, 'Category', ['parent' => $this->uuid($feuille)]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->parentEnBase($nouvelle));
    }

    public function testRacineAyantDesEnfantsNePeutPasDevenirSousCategorie(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes', 'parent' => $racine]);
        $autre = CategoryFactory::createOne(['name' => 'Violoncelle', 'slug' => 'violoncelle']);
        $crawler = $this->client->request('GET', '/admin/category/'.$this->uuid($racine).'/edit');

        $this->soumettre($crawler, 'Category', ['parent' => $this->uuid($autre)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'elle ne peut pas devenir elle-même une sous-catégorie');
        self::assertNull($this->parentEnBase($racine), 'La racine doit rester racine.');
    }

    public function testRacineSansEnfantPeutDevenirSousCategorie(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $vide = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes']);
        $crawler = $this->client->request('GET', '/admin/category/'.$this->uuid($vide).'/edit');

        $this->soumettre($crawler, 'Category', ['parent' => $this->uuid($racine)]);

        self::assertResponseRedirects();
        self::assertSame($this->uuid($racine), $this->parentEnBase($vide));
    }

    public function testParentContenantDesProduitsEstRefuse(): void
    {
        $feuille = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes', 'parent' => CategoryFactory::createOne()]);
        ProductFactory::createOne(['category' => $feuille]);
        $racineAvecProduit = CategoryFactory::createOne(['name' => 'Entretien', 'slug' => 'entretien']);
        ProductFactory::createOne(['category' => $racineAvecProduit]);
        $nouvelle = CategoryFactory::createOne(['name' => 'Chiffons', 'slug' => 'chiffons']);
        $crawler = $this->client->request('GET', '/admin/category/'.$this->uuid($nouvelle).'/edit');

        $this->soumettre($crawler, 'Category', ['parent' => $this->uuid($racineAvecProduit)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le parent choisi contient déjà des produits');
        self::assertNull($this->parentEnBase($nouvelle));
    }

    public function testSuppressionRefuseeSiLaCategorieContientDesProduits(): void
    {
        $vide = CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']); // fournit le jeton CSRF de la page d'index
        $feuille = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes', 'parent' => CategoryFactory::createOne()]);
        ProductFactory::createOne(['category' => $feuille]);

        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($feuille).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Suppression refusée : la catégorie « Cordes » contient des produits.');
        self::assertTrue($this->existe($feuille), 'La catégorie ne doit pas être supprimée.');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product'), 'Le produit doit rester.');
        self::assertTrue($this->existe($vide));
    }

    public function testSuppressionRefuseeSiLaCategorieContientDesSousCategories(): void
    {
        CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']);
        $racine = CategoryFactory::createOne(['name' => 'Violon', 'slug' => 'violon']);
        $enfant = CategoryFactory::createOne(['name' => 'Cordes', 'slug' => 'cordes', 'parent' => $racine]);

        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($racine).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Suppression refusée : la catégorie « Violon » contient des sous-catégories.');
        self::assertTrue($this->existe($racine));
        self::assertTrue($this->existe($enfant));
    }

    public function testSuppressionDUneCategorieVide(): void
    {
        $vide = CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']);
        $autre = CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre']);

        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($vide).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Catégorie supprimée.');
        self::assertFalse($this->existe($vide));
        self::assertTrue($this->existe($autre));
    }

    public function testSuppressionAvecJetonInvalideNeSupprimeRien(): void
    {
        $vide = CategoryFactory::createOne();

        $this->client->request('POST', '/admin/category/'.$this->uuid($vide).'/delete', ['token' => 'falsifie']);

        self::assertTrue($this->existe($vide));
    }

    public function testLeBoutonSupprimerNEstProposeQuePourLesCategoriesVides(): void
    {
        $vide = CategoryFactory::createOne(['name' => 'Catégorie vide', 'slug' => 'vide']);
        $feuille = CategoryFactory::createOne(['name' => 'Avec produit', 'slug' => 'avec-produit', 'parent' => CategoryFactory::createOne(['name' => 'Racine pleine', 'slug' => 'racine-pleine'])]);
        ProductFactory::createOne(['category' => $feuille]);

        $crawler = $this->client->request('GET', '/admin/category');

        self::assertResponseIsSuccessful();
        $lignes = [];
        $crawler->filter('table tbody tr')->each(static function ($tr) use (&$lignes): void {
            $lignes[trim($tr->filter('td')->eq(1)->text()) /* colonne Slug */] = $tr->filter('a.action-delete')->count();
        });
        self::assertArrayHasKey('vide', $lignes, 'La liste doit afficher les catégories : '.json_encode($lignes));
        self::assertSame(1, $lignes['vide'], 'Une catégorie vide peut être supprimée.');
        self::assertSame(0, $lignes['avec-produit'], 'Une catégorie avec produits ne doit pas proposer la suppression.');
        self::assertSame(0, $lignes['racine-pleine'], 'Une catégorie avec enfants ne doit pas proposer la suppression.');
    }
}
