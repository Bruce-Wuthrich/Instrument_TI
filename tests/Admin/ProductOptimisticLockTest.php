<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Product;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Payment\PaymentProcessor;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityUpdatedEvent;

/** Verrou optimiste (colonne `product.version`) sur l'édition d'un produit dans le back-office. */
final class ProductOptimisticLockTest extends AbstractAdminTestCase
{
    private function version(Product $produit): int
    {
        return (int) $this->sql('SELECT version FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function stock(Product $produit): int
    {
        return (int) $this->sql('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function nom(Product $produit): string
    {
        return (string) $this->sql('SELECT name FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    /**
     * Recule `updated_at` : `touch()` n'est détecté par Doctrine que si la date change à la seconde
     * (comparaison des valeurs converties en base), ce qui est le cas d'une vraie édition.
     */
    private function vieillir(Product $produit): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE product SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$produit->getId()->toBinary()]);
    }

    private function pageEdition(Product $produit): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->client->request('GET', '/admin/product/'.$this->uuid($produit).'/edit');
    }

    public function testLeFormulaireDEditionContientLaVersionLue(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);

        $page = $this->pageEdition($produit);

        self::assertSame('1', $page->filter('input[name="Product[expectedVersion]"]')->attr('value'));
    }

    public function testEditionValideIncrementeLaVersionEtEnregistre(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'name' => 'Ancien nom']);
        $page = $this->pageEdition($produit);

        $this->soumettre($page, 'Product', ['name' => 'Nouveau nom', 'stock' => '9']);

        self::assertResponseRedirects();
        self::assertSame('Nouveau nom', $this->nom($produit));
        self::assertSame(9, $this->stock($produit));
        self::assertSame(2, $this->version($produit), 'La version doit être incrémentée.');
    }

    public function testStockModifieParUnPaiementEntreTempsEstConserve(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'name' => 'Violon concurrent']);
        $page = $this->pageEdition($produit); // version lue : 1

        // Entre-temps, un paiement décrémente le stock (3 unités) via le vrai PaymentProcessor.
        $order = OrderFactory::createOne(['lines' => [[$produit, 3]]]);
        self::getContainer()->get(PaymentProcessor::class)->process($order, 'succes');
        self::assertSame(7, $this->stock($produit), 'Pré-condition : stock décrémenté par le paiement.');
        self::assertSame(2, $this->version($produit), 'Pré-condition : la version a été incrémentée par le paiement.');

        // L'administrateur soumet son formulaire périmé (stock affiché : 10).
        $this->soumettre($page, 'Product', ['name' => 'Nom écrasant', 'stock' => '10']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Ce produit a été modifié entre-temps');
        self::assertSame(7, $this->stock($produit), 'Le stock décrémenté par le paiement ne doit pas être écrasé.');
        self::assertSame('Violon concurrent', $this->nom($produit), 'Rien ne doit être enregistré.');
        self::assertSame(2, $this->version($produit));
    }

    public function testApresRechargementLEditionRedevientPossible(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $this->pageEdition($produit);
        $this->em()->getConnection()->executeStatement('UPDATE product SET stock = 7, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $page = $this->pageEdition($produit); // rechargée : version 2
        $this->soumettre($page, 'Product', ['stock' => '20']);

        self::assertResponseRedirects();
        self::assertSame(20, $this->stock($produit));
        self::assertSame(3, $this->version($produit));
    }

    public function testChampVersionAbsentEstRefuse(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'name' => 'Intact']);
        $page = $this->pageEdition($produit);

        $this->soumettre($page, 'Product', ['name' => 'Piraté'], retirer: ['expectedVersion']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Intact', $this->nom($produit));
        self::assertSame(1, $this->version($produit));
    }

    /** @return array<string, array{string}> */
    public static function versionsFalsifiees(): array
    {
        return [
            'trop grande' => ['999'],
            'zéro' => ['0'],
            'négative' => ['-1'],
            'texte' => ['abc'],
            'vide' => [''],
            'décimale' => ['1.0'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versionsFalsifiees')]
    public function testChampVersionFalsifieEstRefuse(string $valeur): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'name' => 'Intact']);
        $page = $this->pageEdition($produit);

        $this->soumettre($page, 'Product', ['name' => 'Piraté', 'expectedVersion' => $valeur]);

        self::assertResponseStatusCodeSame(422, sprintf('La version « %s » doit être refusée.', $valeur));
        self::assertSame('Intact', $this->nom($produit));
        self::assertSame(1, $this->version($produit));
    }

    public function testModificationConcurrenteAvantLeFlushEstCapteeSansErreur500(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'name' => 'Avant']);
        $this->client->disableReboot();
        $page = $this->pageEdition($produit);
        $id = $produit->getId()->toBinary();
        $connexion = $this->em()->getConnection();

        // Simule un autre processus qui modifie le produit après le contrôle du formulaire, juste avant le flush.
        self::getContainer()->get('event_dispatcher')->addListener(
            BeforeEntityUpdatedEvent::class,
            static function () use ($connexion, $id): void {
                $connexion->executeStatement('UPDATE product SET stock = 4, version = version + 1 WHERE id = ?', [$id]);
            },
        );

        $this->soumettre($page, 'Product', ['name' => 'Après', 'stock' => '10']);

        self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), 'Un conflit au flush ne doit pas produire d\'erreur 500.');
        self::assertResponseRedirects(null, null, 'Le conflit renvoie vers la liste avec un message flash.');
        self::assertSame('Avant', $this->nom($produit), 'La modification périmée ne doit pas être enregistrée.');
        self::assertSame(4, $this->stock($produit), 'Le stock de l\'autre processus doit être conservé.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ce produit a été modifié entre-temps');
    }

    public function testEditionQuiNeTouchePasLesChampsMaisAjouteUneImageIncrementeLaVersion(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $this->vieillir($produit);
        $page = $this->pageEdition($produit);

        $this->soumettre(
            $page,
            'Product',
            ['images' => [0 => ['altText' => 'Nouvelle vue', 'position' => '0']]],
            ['images' => [0 => ['imageFile' => ['file' => $this->fichierImage()]]]],
        );

        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM product_image'), 'L\'image doit être ajoutée.');
        self::assertSame(2, $this->version($produit), 'Une édition limitée aux images doit incrémenter la version.');
    }

    public function testSoumissionSansAucunChangementDeChampIncrementeLaVersion(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5]);
        $this->vieillir($produit);
        $page = $this->pageEdition($produit);

        $this->soumettre($page, 'Product');

        self::assertResponseRedirects();
        self::assertSame(2, $this->version($produit), 'touch() force l\'incrément même sans changement de champ.');
    }

    public function testLePaiementFonctionneAvecLaColonneVersionEtLIncremente(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 2]]]);

        $resultat = self::getContainer()->get(PaymentProcessor::class)->process($order, 'succes');

        self::assertTrue($resultat->applied);
        self::assertSame(8, $this->stock($produit));
        self::assertSame(2, $this->version($produit), 'Le paiement doit incrémenter la version du produit.');
    }
}
