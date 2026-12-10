<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Controller\Admin\ProductCrudController;
use App\Entity\Category;
use App\Entity\Product;
use App\Factory\CategoryFactory;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Form\Admin\Model\ProductTranslationInput;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/** Onglets de langue du back-office (ADR 0006 § 8) : produits, catégories, commandes. */
final class CatalogueTranslationTest extends AbstractAdminTestCase
{
    private function feuille(): Category
    {
        return CategoryFactory::createOne(['parent' => CategoryFactory::createOne(['name' => 'Violon'])]);
    }

    /** @return array<string, mixed> */
    private function valeursProduit(Category $categorie): array
    {
        return [
            'name' => 'Violon français',
            'description' => 'Description française.',
            'priceInCents' => '100,00',
            'stock' => '1',
            'category' => $this->uuid($categorie),
            'isPublished' => '1',
        ];
    }

    private function traductionProduit(Product $produit, string $langue): array|false
    {
        return $this->em()->getConnection()->fetchAssociative(
            'SELECT name, description, provenance FROM product_translation WHERE product_id = ? AND locale = ?',
            [$produit->getId()->toBinary(), $langue],
        );
    }

    private function versionProduit(Product $produit): int
    {
        return (int) $this->sql('SELECT version FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function vieillir(Product $produit): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE product SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$produit->getId()->toBinary()]);
    }

    private function pageEditionProduit(Product $produit): Crawler
    {
        return $this->client->request('GET', '/admin/product/'.$this->uuid($produit).'/edit');
    }

    public function testLesQuatreOngletsSontToujoursPresentsSurLeProduit(): void
    {
        $page = $this->client->request('GET', '/admin/product/new');

        self::assertResponseIsSuccessful();
        $onglets = array_map('trim', $page->filter('.form-tabs-tablist a, .nav-tabs a')->each(static fn (Crawler $a): string => $a->text()));
        foreach (['Fiche (français)', 'Anglais', 'Espagnol', 'Néerlandais'] as $attendu) {
            self::assertContains($attendu, $onglets);
        }
        self::assertSelectorExists('[name="Product[translation_nl][description]"]');
    }

    public function testLesQuatreOngletsSontToujoursPresentsSurLaCategorie(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $onglets = array_map('trim', $page->filter('.form-tabs-tablist a, .nav-tabs a')->each(static fn (Crawler $a): string => $a->text()));
        foreach (['Français (référence)', 'Anglais', 'Espagnol', 'Néerlandais'] as $attendu) {
            self::assertContains($attendu, $onglets);
        }
    }

    public function testCreationDUnProduitAvecUneTraductionAnglaise(): void
    {
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', $this->valeursProduit($this->feuille()) + [
            'translation_en' => ['name' => 'French violin', 'description' => 'English description.', 'provenance' => 'Mirecourt'],
        ]);

        self::assertResponseRedirects();
        $produit = $this->em()->getRepository(Product::class)->findOneBy([]);
        self::assertSame(
            ['name' => 'French violin', 'description' => 'English description.', 'provenance' => 'Mirecourt'],
            $this->traductionProduit($produit, 'en'),
        );
        self::assertFalse($this->traductionProduit($produit, 'es'), 'Une langue laissée vide ne crée pas de traduction.');
        self::assertFalse($this->traductionProduit($produit, 'nl'));
    }

    public function testModificationPuisVidageDUneLangueDuProduit(): void
    {
        $produit = ProductFactory::createOne(['translations' => ['es' => ['name' => 'Violín', 'description' => 'Descripción.']]]);
        $this->vieillir($produit);

        $page = $this->pageEditionProduit($produit);
        self::assertSame('Violín', $page->filter('[name="Product[translation_es][name]"]')->attr('value'), 'Le formulaire est prérempli.');
        $this->soumettre($page, 'Product', ['translation_es' => ['name' => 'Violín antiguo', 'provenance' => 'Cremona']]);
        self::assertResponseRedirects();
        self::assertSame(['name' => 'Violín antiguo', 'description' => 'Descripción.', 'provenance' => 'Cremona'], $this->traductionProduit($produit, 'es'));

        $this->vieillir($produit);
        $page = $this->pageEditionProduit($produit);
        $this->soumettre($page, 'Product', ['translation_es' => ['name' => '', 'description' => '', 'provenance' => '']]);
        self::assertResponseRedirects();
        self::assertFalse($this->traductionProduit($produit, 'es'), 'Tout vider retire la traduction.');
    }

    public function testSaisiePartielleDuProduitEstRefuseeAvecLErreurSurLOnglet(): void
    {
        $produit = ProductFactory::createOne();
        $page = $this->pageEditionProduit($produit);

        $crawler = $this->soumettre($page, 'Product', ['translation_nl' => ['name' => 'Viool', 'description' => '']]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->traductionProduit($produit, 'nl'), 'Une langue partielle n\'est pas appliquée.');
        $panneau = $crawler->filter('[name="Product[translation_nl][description]"]')->ancestors()->filter('.tab-pane')->first();
        self::assertStringContainsString('Renseignez au moins le nom et la description, ou videz l\'onglet.', $panneau->text());
    }

    /** @return iterable<string, array{string, string}> langue, champ (produit) */
    public static function erreursDeLongueurDuProduit(): iterable
    {
        yield 'nom anglais trop long' => ['en', 'name'];
        yield 'provenance espagnole trop longue' => ['es', 'provenance'];
    }

    #[DataProvider('erreursDeLongueurDuProduit')]
    public function testErreurDeLongueurDuProduitSousLeChampDeLOnglet(string $langue, string $champ): void
    {
        $produit = ProductFactory::createOne();
        $page = $this->pageEditionProduit($produit);
        $valeurs = ['name' => 'Violin', 'description' => 'A violin.', 'provenance' => 'Cremona'];
        $valeurs[$champ] = str_repeat('a', 256);

        $crawler = $this->soumettre($page, 'Product', ['translation_'.$langue => $valeurs]);

        self::assertResponseStatusCodeSame(422);
        $nom = 'Product[translation_'.$langue.']['.$champ.']';
        $champHtml = $crawler->filter('[name="'.$nom.'"]')->first();
        $groupe = $champHtml->ancestors()->filter('.form-group')->first();
        self::assertStringContainsString('has-error', (string) $groupe->attr('class'));
        self::assertCount(1, $groupe->filter('.invalid-feedback'), 'Un seul message sous le champ.');
        self::assertStringContainsString('255', $groupe->filter('.invalid-feedback')->text());
        $panneau = $champHtml->ancestors()->filter('.tab-pane')->first();
        self::assertStringContainsString('active', (string) $panneau->attr('class'), 'L\'onglet en erreur est actif.');
        $lien = $crawler->filter('.nav-tabs a[href="#'.$panneau->attr('id').'"], .form-tabs-tablist a[href="#'.$panneau->attr('id').'"]')->first();
        self::assertCount(1, $lien->filter('.badge-danger'), 'Le titre porte un indicateur d\'erreur.');
        self::assertCount(1, $crawler->filter('form[name="Product"] .invalid-feedback'), 'Aucune erreur globale ni doublon.');
    }

    public function testLeMappageCibleLaLangueSansChampPrecis(): void
    {
        $options = $this->getContainer()->get(ProductCrudController::class);
        $methode = new \ReflectionMethod($options, 'withTranslationErrorMapping');
        $mapping = $methode->invoke($options, KeyValueStore::new(), ProductTranslationInput::class)->get('error_mapping');

        self::assertSame('translation_nl', $mapping['translations[nl]']);
        self::assertSame('translation_en.provenance', $mapping['translations[en].provenance']);
        self::assertArrayNotHasKey('translations[en].slug', $mapping, 'Les champs viennent du type de traduction du produit.');
    }

    public function testVerrouOptimisteDeclencheParUneTraductionSeule(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $this->vieillir($produit);
        $premiere = $this->pageEditionProduit($produit);
        $copie = $this->pageEditionProduit($produit); // même version lue

        $this->soumettre($premiere, 'Product', ['translation_en' => ['name' => 'Violin', 'description' => 'A violin.']]);
        self::assertResponseRedirects();
        self::assertSame(2, $this->versionProduit($produit), 'Une traduction seule incrémente la version.');

        $crawler = $this->soumettre($copie, 'Product', ['translation_es' => ['name' => 'Violín', 'description' => 'Un violín.']]);
        self::assertResponseStatusCodeSame(422);
        // Erreur réellement globale (aucune langue, aucun champ) : signalée en haut de page, pas dans un onglet.
        self::assertStringContainsString('modifié entre-temps', $crawler->filter('body')->text());
        self::assertFalse($this->traductionProduit($produit, 'es'), 'Le second formulaire, périmé, est refusé.');
    }

    public function testColonneTraductionsDeLIndexEtDetailDuProduit(): void
    {
        $produit = ProductFactory::createOne(['translations' => [
            'en' => ['name' => 'Violin', 'description' => 'Fine violin.'],
            'es' => ['name' => 'Violín', 'description' => 'Buen violín.', 'provenance' => 'Cremona'],
        ]]);

        $this->client->request('GET', '/admin/product');
        self::assertSelectorTextContains('table', 'Traductions');
        self::assertSelectorTextContains('table tbody', 'EN ES —');

        $this->client->request('GET', '/admin/product/'.$this->uuid($produit));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Buen violín.');
        self::assertSelectorTextContains('body', 'Néerlandais');
        self::assertSelectorTextContains('body', 'non traduit');
    }

    public function testCreationDUneCategorieAvecSlugGenereDepuisLeNomTraduit(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $this->soumettre($page, 'Category', [
            'name' => 'Cordes',
            'slug' => 'cordes',
            'translation_en' => ['name' => 'Strings & Bows', 'slug' => '', 'description' => 'All strings.'],
            'translation_es' => ['name' => 'Cuerdas', 'slug' => 'cuerdas-es'],
        ]);

        self::assertResponseRedirects();
        $lignes = $this->em()->getConnection()->fetchAllKeyValue('SELECT locale, slug FROM category_translation');
        self::assertSame(['en' => 'strings-and-bows', 'es' => 'cuerdas-es'], $lignes);
    }

    public function testModificationEtVidageDUneLangueDeLaCategorie(): void
    {
        $categorie = CategoryFactory::createOne(['name' => 'Archets', 'slug' => 'archets', 'translations' => ['nl' => ['name' => 'Strijkstokken', 'slug' => 'strijkstokken']]]);
        $page = $this->client->request('GET', '/admin/category/'.$this->uuid($categorie).'/edit');
        $this->soumettre($page, 'Category', ['translation_nl' => ['name' => 'Bogen']]);
        self::assertResponseRedirects();
        self::assertSame('Bogen', $this->sql('SELECT name FROM category_translation WHERE locale = ?', ['nl']));

        $page = $this->client->request('GET', '/admin/category/'.$this->uuid($categorie).'/edit');
        $this->soumettre($page, 'Category', ['translation_nl' => ['name' => '', 'slug' => '', 'description' => '']]);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM category_translation'));
    }

    public function testSaisiePartielleDeLaCategorieEstRefusee(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', [
            'name' => 'Cordes',
            'slug' => 'cordes',
            'translation_en' => ['name' => '', 'slug' => 'strings'],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM category'));
        $panneau = $crawler->filter('[name="Category[translation_en][name]"]')->ancestors()->filter('.tab-pane')->first();
        self::assertStringContainsString('Renseignez au moins le nom, ou videz l\'onglet.', $panneau->text());
    }

    public function testSlugTraduitEnDoublonDansLaMemeLangueEstRefuse(): void
    {
        CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre', 'translations' => ['en' => ['name' => 'Strings', 'slug' => 'strings']]]);
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', ['name' => 'Cordes', 'slug' => 'cordes', 'translation_en' => ['name' => 'Strings', 'slug' => '']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertErreurSousLeSlug($crawler, 'Category[translation_en][slug]', 'est déjà utilisé par une autre catégorie dans cette langue');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM category'));
    }

    public function testSlugTraduitEgalAuSlugFrancaisDUneAutreCategorieEstRefuse(): void
    {
        CategoryFactory::createOne(['name' => 'Entretien', 'slug' => 'entretien']);
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', ['name' => 'Soin', 'slug' => 'soin', 'translation_nl' => ['name' => 'Onderhoud', 'slug' => 'entretien']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertErreurSousLeSlug($crawler, 'Category[translation_nl][slug]', 'est déjà le slug français d\'une autre catégorie');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM category'));
    }

    public function testSlugFrancaisEgalAuSlugTraduitDUneAutreCategorieEstRefuse(): void
    {
        CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre', 'translations' => ['es' => ['name' => 'Cuerdas', 'slug' => 'cuerdas']]]);
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', ['name' => 'Cuerdas', 'slug' => 'cuerdas']);

        self::assertResponseStatusCodeSame(422);
        $this->assertErreurSousLeSlug($crawler, 'Category[slug]', 'est déjà le slug traduit d\'une autre catégorie');
    }

    public function testSlugMalFormeNAfficheQuUnSeulMessageSousLeChamp(): void
    {
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', ['name' => 'Cordes', 'slug' => 'cordes', 'translation_en' => ['name' => 'Strings', 'slug' => 'Bad Slug!']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertErreurSousLeSlug($crawler, 'Category[translation_en][slug]', 'Le slug ne peut contenir');
        self::assertSame(1, substr_count($crawler->filter('body')->text(), 'Le slug ne peut contenir que'), 'Un seul message pour un slug mal formé.');
    }

    public function testLOngletEnErreurEstActifEtPorteUnIndicateur(): void
    {
        CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre', 'translations' => ['es' => ['name' => 'Cuerdas', 'slug' => 'cuerdas']]]);
        $page = $this->client->request('GET', '/admin/category/new');

        $crawler = $this->soumettre($page, 'Category', ['name' => 'Soin', 'slug' => 'soin', 'translation_es' => ['name' => 'Cuerdas', 'slug' => 'cuerdas']]);

        self::assertResponseStatusCodeSame(422);
        $panneau = $crawler->filter('[name="Category[translation_es][slug]"]')->ancestors()->filter('.tab-pane')->first();
        self::assertStringContainsString('active', (string) $panneau->attr('class'), 'L\'onglet en erreur est actif.');
        $lien = $crawler->filter('.nav-tabs a[href="#'.$panneau->attr('id').'"], .form-tabs-tablist a[href="#'.$panneau->attr('id').'"]')->first();
        self::assertStringContainsString('active', (string) $lien->attr('class'));
        self::assertCount(1, $lien->filter('.badge-danger'), 'Le titre porte un indicateur d\'erreur.');
    }

    /** L'erreur figure dans l'élément d'erreur du groupe du champ, lui-même dans le panneau d'onglet attendu. */
    private function assertErreurSousLeSlug(Crawler $crawler, string $nomChamp, string $message): void
    {
        $champ = $crawler->filter('[name="'.$nomChamp.'"]')->first();
        self::assertCount(1, $champ, 'Le champ '.$nomChamp.' existe.');
        $groupe = $champ->ancestors()->filter('.form-group')->first();
        self::assertStringContainsString('has-error', (string) $groupe->attr('class'));
        self::assertStringContainsString($message, $groupe->filter('.invalid-feedback')->text(), 'Erreur sous le champ.');
        self::assertStringContainsString('tab-pane', (string) $champ->ancestors()->filter('.tab-pane')->first()->attr('class'));
        // Aucune erreur ne reste seulement dans l'en-tête du formulaire (hors des groupes de champs).
        $orphelines = $crawler->filter('form[name="Category"] .invalid-feedback')->reduce(
            static fn (Crawler $n): bool => 0 === $n->ancestors()->filter('.form-group')->count(),
        );
        self::assertCount(0, $orphelines, 'Aucune erreur globale en dehors des champs.');
    }

    public function testColonneTraductionsEtDetailDeLaCategorie(): void
    {
        $categorie = CategoryFactory::createOne(['translations' => ['nl' => ['name' => 'Snaren', 'slug' => 'snaren']]]);

        $this->client->request('GET', '/admin/category');
        self::assertSelectorTextContains('table tbody', '— — NL');

        $this->client->request('GET', '/admin/category/'.$this->uuid($categorie));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'snaren');
    }

    public function testLaLangueDeLaCommandeEstAfficheeEnLectureSeule(): void
    {
        $commande = OrderFactory::createOne(['locale' => 'es']);

        $this->client->request('GET', '/admin/order');
        self::assertSelectorTextContains('table', 'Espagnol');

        $this->client->request('GET', '/admin/order/'.$this->uuid($commande));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Langue');
        self::assertSelectorTextContains('body', 'Espagnol');
    }
}
