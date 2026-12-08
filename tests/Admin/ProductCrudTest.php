<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Product;
use App\Factory\CategoryFactory;
use App\Factory\ProductFactory;

/** CRUD des produits du back-office : création, validation, images, suppression. */
final class ProductCrudTest extends AbstractAdminTestCase
{
    private function categorieFeuille(): \App\Entity\Category
    {
        return CategoryFactory::createOne(['parent' => CategoryFactory::createOne(['name' => 'Violon'])]);
    }

    /** @return array<string, mixed> valeurs minimales valides */
    private function valeursValides(\App\Entity\Category $categorie): array
    {
        return [
            'name' => 'Violon Stradivari réplique',
            'description' => 'Un très beau violon.',
            'priceInCents' => '1234,56',
            'stock' => '3',
            'category' => $this->uuid($categorie),
            'isPublished' => '1',
        ];
    }

    public function testCreationValideStockeLePrixEnCentimesEntiers(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', $this->valeursValides($categorie));

        self::assertResponseRedirects(null, null, 'Une création valide redirige.');
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT name, price_in_cents, stock, is_published, version FROM product');
        self::assertNotFalse($ligne, 'Le produit doit être enregistré.');
        self::assertSame('Violon Stradivari réplique', $ligne['name']);
        self::assertSame(123456, (int) $ligne['price_in_cents'], '1 234,56 € doit devenir 123456 centimes, sans arrondi flottant.');
        self::assertSame(3, (int) $ligne['stock']);
        self::assertSame(1, (int) $ligne['is_published']);
        self::assertSame(1, (int) $ligne['version'], 'La version initiale doit être 1.');

        $produit = $this->em()->getRepository(Product::class)->findOneBy([]);
        self::assertIsInt($produit->getPriceInCents(), 'Le prix doit être un entier.');
    }

    public function testPrixEgalAuPlafondEstAccepte(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', ['priceInCents' => '5000000,00'] + $this->valeursValides($categorie));

        self::assertResponseRedirects();
        self::assertSame(500_000_000, (int) $this->sql('SELECT price_in_cents FROM product'));
    }

    public function testPrixAuDessusDuPlafondEstRefuse(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', ['priceInCents' => '5000000,01'] + $this->valeursValides($categorie));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le prix ne peut pas dépasser 5 000 000 €.');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'), 'Aucun produit ne doit être créé.');
    }

    public function testPrixNulOuNegatifEstRefuse(): void
    {
        $categorie = $this->categorieFeuille();
        foreach (['0,00', '-5,00'] as $prix) {
            $page = $this->client->request('GET', '/admin/product/new');
            $this->soumettre($page, 'Product', ['priceInCents' => $prix] + $this->valeursValides($categorie));
            self::assertResponseStatusCodeSame(422, 'Le prix '.$prix.' doit être refusé.');
        }
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
    }

    public function testCreationVideAfficheLesErreursSansErreur500(): void
    {
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', ['category' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le nom du produit est obligatoire.');
        self::assertSelectorTextContains('body', 'La description est obligatoire.');
        self::assertSelectorTextContains('body', 'La catégorie est obligatoire.');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
    }

    public function testCategorieRacineEstRefusee(): void
    {
        $racine = CategoryFactory::createOne(['name' => 'Racine seule']);
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre($page, 'Product', ['category' => $this->uuid($racine)] + $this->valeursValides($racine));

        self::assertResponseStatusCodeSame(422, 'Une catégorie racine n\'est pas un choix valide.');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
    }

    public function testSeulesLesSousCategoriesSontProposees(): void
    {
        $feuille = $this->categorieFeuille();
        $racine = $feuille->getParent();

        $crawler = $this->client->request('GET', '/admin/product/new');

        $options = $crawler->filter('select[name="Product[category]"] option')->extract(['value']);
        self::assertContains($this->uuid($feuille), $options);
        self::assertNotContains($this->uuid($racine), $options, 'Les racines ne doivent pas être proposées.');
    }

    public function testCreationAvecPlusieursImagesRegenereLesNomsDeFichier(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre(
            $page,
            'Product',
            $this->valeursValides($categorie) + ['images' => [
                0 => ['altText' => 'Vue de face', 'position' => '0'],
                1 => ['altText' => 'Vue de dos', 'position' => '1'],
            ]],
            ['images' => [
                0 => ['imageFile' => ['file' => $this->fichierImage('violons-1.jpg')]],
                1 => ['imageFile' => ['file' => $this->fichierImage('violons-2.jpg')]],
            ]],
        );

        self::assertResponseRedirects(null, null, 'La création avec images doit réussir.');
        $images = $this->em()->getConnection()->fetchAllAssociative('SELECT image_filename, alt_text, position FROM product_image ORDER BY position');
        self::assertCount(2, $images, 'Deux images doivent être enregistrées.');
        self::assertSame([0, 1], array_map(static fn (array $i): int => (int) $i['position'], $images));
        self::assertSame('Vue de face', $images[0]['alt_text']);
        $dossier = self::getContainer()->getParameter('kernel.project_dir').'/var/test-uploads/products/';
        foreach ($images as $image) {
            self::assertNotContains($image['image_filename'], ['violons-1.jpg', 'violons-2.jpg'], 'Le nom de fichier doit être régénéré.');
            self::assertMatchesRegularExpression('/\.jpe?g$/i', $image['image_filename']);
            self::assertFileExists($dossier.$image['image_filename'], 'Le fichier doit exister sur le disque.');
        }
        self::assertNotSame($images[0]['image_filename'], $images[1]['image_filename']);
    }

    public function testImageDeMauvaisTypeMimeEstRefusee(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre(
            $page,
            'Product',
            $this->valeursValides($categorie) + ['images' => [0 => ['altText' => 'x', 'position' => '0']]],
            ['images' => [0 => ['imageFile' => ['file' => $this->fichierFactice('script.jpg', 'text/plain', '<?php echo 1;')]]]],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Format d\'image non autorisé');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product_image'));
    }

    public function testImageDePlusDeDeuxMegaOctetsEstRefusee(): void
    {
        $categorie = $this->categorieFeuille();
        $page = $this->client->request('GET', '/admin/product/new');
        // JPEG valide complété par des octets nuls : le type MIME reste image/jpeg, seule la taille dépasse 2 Mo.
        $gros = $this->fichierFactice(
            'gros.jpg',
            'image/jpeg',
            (string) file_get_contents(dirname(__DIR__, 2).'/fixtures/images/violons-1.jpg').str_repeat("\0", 2_200_000),
        );

        $this->soumettre(
            $page,
            'Product',
            $this->valeursValides($categorie) + ['images' => [0 => ['altText' => 'x', 'position' => '0']]],
            ['images' => [0 => ['imageFile' => ['file' => $gros]]]],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'L\'image est trop volumineuse');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
    }

    public function testSuppressionDUnProduit(): void
    {
        $produit = ProductFactory::createOne(['imagesCount' => 1]);
        $autre = ProductFactory::createOne();
        $id = $this->uuid($produit);

        $this->supprimer('/admin/product', '/admin/product/'.$id.'/delete');

        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product WHERE id = ?', [$produit->getId()->toBinary()]), 'Le produit doit être supprimé.');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product_image'), 'Ses images doivent l\'être aussi.');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product WHERE id = ?', [$autre->getId()->toBinary()]), 'Les autres produits restent.');
    }

    public function testSuppressionAvecJetonInvalideNeSupprimeRien(): void
    {
        $produit = ProductFactory::createOne();

        $this->client->request('POST', '/admin/product/'.$this->uuid($produit).'/delete', ['token' => 'falsifie']);

        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product'), 'Un jeton CSRF invalide ne doit rien supprimer.');
    }

    public function testSuppressionDUnProduitVenduEstRefuseeEtLeSnapshotResteIntact(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Violon vendu', 'priceInCents' => 99_900, 'stock' => 3, 'isPublished' => true]);
        $order = \App\Factory\OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        ProductFactory::createOne(); // fournit le jeton CSRF de la page d'index (le produit vendu n'a plus de bouton)

        $this->supprimer('/admin/product', '/admin/product/'.$this->uuid($produit).'/delete');

        self::assertResponseRedirects();
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT product_name, unit_price_in_cents, product_id FROM order_item WHERE order_id = ?', [$order->getId()->toBinary()]);
        self::assertSame('Violon vendu', $ligne['product_name'], 'Le snapshot du nom doit survivre à la suppression du produit.');
        self::assertSame(99_900, (int) $ligne['unit_price_in_cents']);
        self::assertNotNull($ligne['product_id'], 'Un produit déjà vendu n\'est plus supprimable : la référence reste.');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product WHERE id = ?', [$produit->getId()->toBinary()]));
    }

    public function testDetailProduitAfficheLesImages(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Violon détaillé', 'imagesCount' => 2]);

        $this->client->request('GET', '/admin/product/'.$this->uuid($produit));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Violon détaillé');
        self::assertSelectorTextContains('body', 'position 0');
        self::assertSelectorTextContains('body', 'position 1');
    }

    public function testDetailProduitSansImageIndiqueAucuneImage(): void
    {
        $produit = ProductFactory::createOne();

        $this->client->request('GET', '/admin/product/'.$this->uuid($produit));

        self::assertSelectorTextContains('body', 'Aucune image');
    }
}
