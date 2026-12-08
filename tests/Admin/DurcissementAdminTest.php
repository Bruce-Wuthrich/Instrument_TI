<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Factory\CategoryFactory;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityUpdatedEvent;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Correctifs d'audit du back-office (étape 12) : produit vendu, flashes sans XSS, images (dimensions, fichier
 * corrompu), conflit de version sur l'interrupteur « Publié », dernier administrateur, journal d'audit.
 */
final class DurcissementAdminTest extends AbstractAdminTestCase
{
    private string $journal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journal = self::getContainer()->getParameter('kernel.logs_dir').'/admin_test.log';
        (new Filesystem())->remove($this->journal);
    }

    private function contenuJournal(): string
    {
        return is_file($this->journal) ? (string) file_get_contents($this->journal) : '';
    }

    private function existe(string $table, object $entite): bool
    {
        return 1 === (int) $this->sql(sprintf('SELECT COUNT(*) FROM `%s` WHERE id = ?', $table), [$entite->getId()->toBinary()]);
    }

    // --- Produit déjà vendu ---

    public function testProduitVenduNAPlusDeBoutonSupprimerMaisUnProduitLibreSi(): void
    {
        $vendu = ProductFactory::createOne(['name' => 'Vendu', 'stock' => 5, 'isPublished' => true]);
        ProductFactory::createOne(['name' => 'Libre']);
        OrderFactory::createOne(['lines' => [[$vendu, 1]]]);

        $crawler = $this->client->request('GET', '/admin/product');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.action-delete'), 'Seul le produit libre propose la suppression.');
        $this->client->request('GET', '/admin/product/'.$this->uuid($vendu));
        self::assertCount(0, $this->client->getCrawler()->filter('a.action-delete'), 'Pas de suppression sur la fiche d\'un produit vendu.');
    }

    public function testSuppressionDUnProduitVenduEstRefusee(): void
    {
        $vendu = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $libre = ProductFactory::createOne();
        OrderFactory::createOne(['lines' => [[$vendu, 1]]]);
        $jeton = $this->jetonSuppression('/admin/product');

        $this->client->request('POST', '/admin/product/'.$this->uuid($vendu).'/delete', ['token' => $jeton]);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Produit déjà vendu : dépubliez-le plutôt');
        self::assertTrue($this->existe('product', $vendu));
        self::assertTrue($this->existe('product', $libre));
        self::assertStringNotContainsString('product.deleted', $this->contenuJournal());
    }

    public function testSuppressionGroupeeIgnoreLesProduitsVendusEtSupprimeLesAutres(): void
    {
        $vendu = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $libre = ProductFactory::createOne();
        OrderFactory::createOne(['lines' => [[$vendu, 1]]]);
        $crawler = $this->client->request('GET', '/admin/product');
        $bouton = $crawler->filter('[data-action-batch][data-action-url]')->first();

        $this->client->request('POST', $bouton->attr('data-action-url'), [
            'batchActionName' => 'batchDelete',
            'entityFqcn' => \App\Entity\Product::class,
            'batchActionCsrfToken' => $bouton->attr('data-action-csrf-token'),
            'batchActionEntityIds' => [$this->uuid($vendu), $this->uuid($libre)],
        ]);

        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->existe('product', $vendu), 'Le produit vendu ne doit pas être supprimé en lot.');
        self::assertFalse($this->existe('product', $libre), 'Le produit libre est supprimé.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Produit déjà vendu : dépubliez-le plutôt');
    }

    public function testSuppressionDUnProduitLibreEstJournalisee(): void
    {
        $libre = ProductFactory::createOne();
        ProductFactory::createOne();

        $this->supprimer('/admin/product', '/admin/product/'.$this->uuid($libre).'/delete');

        $journal = $this->contenuJournal();
        self::assertStringContainsString('product.deleted', $journal);
        self::assertStringContainsString($this->uuid($libre), $journal);
        self::assertStringContainsString('admin@bo.test', $journal, 'Le journal indique qui a agi.');
    }

    // --- Interrupteur « Publié » (ajaxEdit) ---

    private function urlInterrupteurPublie(): string
    {
        $crawler = $this->client->request('GET', '/admin/product');
        foreach ($crawler->filter('[data-toggle-url]') as $noeud) {
            $url = $noeud instanceof \DOMElement ? $noeud->getAttribute('data-toggle-url') : '';
            if (str_contains($url, 'fieldName=isPublished')) {
                return html_entity_decode($url);
            }
        }
        self::fail('Interrupteur « Publié » introuvable sur la liste.');
    }

    public function testInterrupteurPublieFonctionneSansConflit(): void
    {
        $produit = ProductFactory::createOne(['isPublished' => true]);
        $url = $this->urlInterrupteurPublie();

        $this->client->request('PATCH', $url.'&newValue=false', server: ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        self::assertResponseIsSuccessful();
        self::assertSame(0, (int) $this->sql('SELECT is_published FROM product WHERE id = ?', [$produit->getId()->toBinary()]));
    }

    public function testInterrupteurPublieEnConflitRepondEn409(): void
    {
        $produit = ProductFactory::createOne(['isPublished' => true, 'stock' => 10]);
        $url = $this->urlInterrupteurPublie();
        $this->client->disableReboot();
        $id = $produit->getId()->toBinary();
        $connexion = $this->em()->getConnection();
        self::getContainer()->get('event_dispatcher')->addListener(
            BeforeEntityUpdatedEvent::class,
            static function () use ($connexion, $id): void {
                $connexion->executeStatement('UPDATE product SET stock = 4, version = version + 1 WHERE id = ?', [$id]);
            },
        );

        $this->client->request('PATCH', $url.'&newValue=false', server: ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        self::assertResponseStatusCodeSame(409, 'Un conflit de version ne doit pas répondre comme un succès.');
        self::assertSame(1, (int) $this->sql('SELECT is_published FROM product WHERE id = ?', [$id]), 'Le produit reste publié.');
        self::assertSame(4, (int) $this->sql('SELECT stock FROM product WHERE id = ?', [$id]));
    }

    // --- Flashes sans donnée saisie ---

    public function testFlashDeSuppressionDeCategorieNEchoPasLeNom(): void
    {
        $xss = '<img src=x onerror=alert(1)>';
        CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']);
        $racine = CategoryFactory::createOne(['name' => $xss, 'slug' => 'xss']);
        CategoryFactory::createOne(['name' => 'Enfant', 'slug' => 'enfant', 'parent' => $racine]);

        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($racine).'/delete');
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Suppression refusée : la catégorie contient des sous-catégories.');
        self::assertSelectorNotExists('img[onerror]', 'Le nom saisi ne doit jamais devenir une balise exécutable.');
        self::assertSelectorNotExists('.alert img, .flash-message img');
    }

    public function testFlashDeCategorieAvecProduitsNEchoPasLeNom(): void
    {
        CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']);
        $feuille = CategoryFactory::createOne(['name' => '<script>alert(1)</script>', 'slug' => 'xss', 'parent' => CategoryFactory::createOne()]);
        ProductFactory::createOne(['category' => $feuille]);

        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($feuille).'/delete');
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Suppression refusée : la catégorie contient des produits.');
        self::assertStringNotContainsString('<script>alert(1)', (string) $this->client->getResponse()->getContent(), 'Le nom saisi ne doit pas apparaître non échappé.');
    }

    // --- Images : dimensions et fichier corrompu ---

    private function soumettreImage(\Symfony\Component\HttpFoundation\File\UploadedFile $fichier): void
    {
        $categorie = CategoryFactory::createOne(['parent' => CategoryFactory::createOne(['name' => 'Violon'])]);
        $page = $this->client->request('GET', '/admin/product/new');

        $this->soumettre(
            $page,
            'Product',
            [
                'name' => 'Violon', 'description' => 'Description', 'priceInCents' => '100,00', 'stock' => '1',
                'category' => $this->uuid($categorie), 'isPublished' => '1',
                'images' => [0 => ['altText' => 'x', 'position' => '0']],
            ],
            ['images' => [0 => ['imageFile' => ['file' => $fichier]]]],
        );
    }

    private function pngVide(int $largeur, int $hauteur): \Symfony\Component\HttpFoundation\File\UploadedFile
    {
        $image = imagecreatetruecolor($largeur, $hauteur);
        ob_start();
        imagepng($image);
        $octets = (string) ob_get_clean();

        return $this->fichierFactice('grande.png', 'image/png', $octets);
    }

    public function testImageTropLargeEstRefusee(): void
    {
        $this->soumettreImage($this->pngVide(6001, 10));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'L\'image est trop large');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product'));
    }

    public function testImageTropHauteEstRefusee(): void
    {
        $this->soumettreImage($this->pngVide(10, 6001));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'L\'image est trop haute');
    }

    public function testImageAuxDimensionsLimitesEstAcceptee(): void
    {
        $this->soumettreImage($this->pngVide(6000, 10));

        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product_image'));
    }

    public function testImageCorrompueEstRefusee(): void
    {
        // PNG valide (dimensions lisibles) dont les données de pixels sont tronquées : le décodage échoue.
        $image = imagecreatetruecolor(80, 80);
        for ($i = 0; $i < 6400; ++$i) {
            imagesetpixel($image, $i % 80, intdiv($i, 80), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($image, null, 0);
        $png = (string) ob_get_clean();
        $corrompu = substr($png, 0, (int) (\strlen($png) / 2));

        $this->soumettreImage($this->fichierFactice('casse.png', 'image/png', $corrompu));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'corrompu');
        self::assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM product_image'));
    }

    // --- Dernier administrateur ---

    public function testRetraitDuRoleAdminDuDernierAdministrateurEstRefuse(): void
    {
        $autre = UserFactory::new()->admin()->create();
        $page = $this->client->request('GET', '/admin/user/'.$this->uuid($autre).'/edit');
        $this->client->disableReboot();
        $connexion = $this->em()->getConnection();
        $idActeur = $this->admin->getId()->toBinary();
        // Concurrence : entre le contrôle d'accès et l'enregistrement, l'acteur perd son rôle (autre session).
        self::getContainer()->get('event_dispatcher')->addListener(
            BeforeEntityUpdatedEvent::class,
            static function () use ($connexion, $idActeur): void {
                $connexion->executeStatement("UPDATE `user` SET roles = '[]' WHERE id = ?", [$idActeur]);
            },
        );

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseRedirects();
        self::assertStringContainsString('ROLE_ADMIN', (string) $this->sql('SELECT roles FROM `user` WHERE id = ?', [$autre->getId()->toBinary()]), 'Le dernier administrateur est conservé.');
        self::assertStringNotContainsString('user.roles_changed', $this->contenuJournal());
    }

    public function testRetraitDuRoleAdminAvecUnAutreAdministrateurReussitEtEstJournalise(): void
    {
        $autre = UserFactory::new()->admin()->create();
        $page = $this->client->request('GET', '/admin/user/'.$this->uuid($autre).'/edit');

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('ROLE_ADMIN', (string) $this->sql('SELECT roles FROM `user` WHERE id = ?', [$autre->getId()->toBinary()]));
        $journal = $this->contenuJournal();
        self::assertStringContainsString('user.roles_changed', $journal);
        self::assertStringContainsString($this->uuid($autre), $journal);
        self::assertStringContainsString('"before":["ROLE_ADMIN","ROLE_USER"]', $journal);
        self::assertStringContainsString('"after":["ROLE_USER"]', $journal);
        self::assertStringNotContainsString('password', strtolower($journal), 'Aucune donnée sensible dans le journal.');
    }

    public function testPromotionJournalisee(): void
    {
        $user = UserFactory::createOne();
        $page = $this->client->request('GET', '/admin/user/'.$this->uuid($user).'/edit');

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER', 'ROLE_ADMIN']], remplacer: ['roles']);

        self::assertStringContainsString('"after":["ROLE_ADMIN","ROLE_USER"]', $this->contenuJournal());
    }

    // --- Journal d'audit ---

    public function testTransitionDeCommandeJournalisee(): void
    {
        $order = OrderFactory::createOne(['status' => \App\Enum\OrderStatus::Paid]);
        $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        $this->client->submitForm('Expédier');

        $journal = $this->contenuJournal();
        self::assertStringContainsString('order.transition', $journal);
        self::assertStringContainsString($this->uuid($order), $journal);
        self::assertStringContainsString('"transition":"ship"', $journal);
        self::assertStringContainsString('"from":"paid"', $journal);
        self::assertStringContainsString('"to":"shipped"', $journal);
        self::assertStringContainsString('admin@bo.test', $journal);
    }

    public function testSuppressionDeCategorieEtDUtilisateurJournalisees(): void
    {
        CategoryFactory::createOne(['name' => 'Autre', 'slug' => 'autre']);
        $vide = CategoryFactory::createOne(['name' => 'Vide', 'slug' => 'vide']);
        $this->supprimer('/admin/category', '/admin/category/'.$this->uuid($vide).'/delete');
        $user = UserFactory::createOne();
        $this->supprimer('/admin/user', '/admin/user/'.$this->uuid($user).'/delete');

        $journal = $this->contenuJournal();
        self::assertStringContainsString('category.deleted', $journal);
        self::assertStringContainsString($this->uuid($vide), $journal);
        self::assertStringContainsString('user.deleted', $journal);
        self::assertStringContainsString($this->uuid($user), $journal);
    }
}
