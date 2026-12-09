<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Product;
use App\Factory\ProductFactory;
use App\Service\PriceFormatter;
use App\Tests\Support\ActionLiveTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Cas limites des composants Live du panier complétant CartTest (étape 12). */
final class CartLiveLimitesTest extends WebTestCase
{
    use ActionLiveTrait;
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function produit(array $extra = []): Product
    {
        return ProductFactory::createOne($extra + ['priceInCents' => 1999, 'stock' => 5, 'isPublished' => true]);
    }

    private function quantiteAffichee(): ?string
    {
        $champ = $this->client->getCrawler()->filter('.cart-qty input');

        return \count($champ) > 0 ? $champ->first()->attr('value') : null;
    }

    private function panierVide(): bool
    {
        return str_contains($this->client->getResponse()->getContent(), 'Votre panier est vide');
    }

    public function testIncrementerUnProduitAbsentDuPanierNEnAjouteAucun(): void
    {
        $dansLePanier = $this->produit();
        $absent = $this->produit(['name' => 'Absent du panier']);
        $this->ajouterAuPanier($dansLePanier, 1);

        $this->actionLive('/fr/panier', 'CartLiveComponent', 'increment', ['id' => $absent->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Absent du panier', $this->client->getResponse()->getContent(), 'L\'action increment ne doit pas pouvoir ajouter un produit.');
        $this->client->request('GET', '/fr/panier');
        self::assertCount(1, $this->client->getCrawler()->filter('.cart-qty input'));
    }

    public function testActionsAvecIdentifiantInvalideOuInconnuNeCassentRien(): void
    {
        $p = $this->produit();
        $this->ajouterAuPanier($p, 2);

        foreach (['increment', 'decrement', 'remove'] as $action) {
            foreach (['pas-un-uuid', (string) new UuidV7(), ''] as $id) {
                $this->actionLive('/fr/panier', 'CartLiveComponent', $action, ['id' => $id]);
                self::assertResponseIsSuccessful(sprintf('%s avec « %s » ne doit pas provoquer d\'erreur.', $action, $id));
                self::assertSame('2', $this->quantiteAffichee(), 'Le panier ne doit pas être modifié.');
            }
        }
    }

    public function testSaisieNegativeOuNulleSupprimeLaLigne(): void
    {
        foreach ([0, -3] as $saisie) {
            $p = $this->produit();
            $this->ajouterAuPanier($p, 2);

            $this->actionLive('/fr/panier', 'CartLiveComponent', '', updated: ['quantities.'.$p->getId()->toRfc4122() => $saisie]);

            self::assertResponseIsSuccessful();
            self::assertTrue($this->panierVide(), sprintf('La saisie %d doit supprimer la ligne.', $saisie));
            $this->actionLive('/fr/panier', 'CartLiveComponent', 'clear');
        }
    }

    public function testSaisieNonNumeriqueEstIgnoree(): void
    {
        $p = $this->produit();
        $this->ajouterAuPanier($p, 2);

        $this->actionLive('/fr/panier', 'CartLiveComponent', '', updated: ['quantities.'.$p->getId()->toRfc4122() => 'abc']);

        self::assertSame('2', $this->quantiteAffichee(), 'Une saisie non numérique ne doit rien changer.');
    }

    public function testSaisieAuDessusDuStockAfficheUneNotice(): void
    {
        $p = $this->produit(['stock' => 3]);
        $this->ajouterAuPanier($p, 1);

        $this->actionLive('/fr/panier', 'CartLiveComponent', '', updated: ['quantities.'.$p->getId()->toRfc4122() => 99]);

        self::assertSame('3', $this->quantiteAffichee());
        self::assertStringContainsString('Quantité réduite au stock disponible', $this->client->getResponse()->getContent());
    }

    public function testSaisieSurUnProduitAbsentDuPanierNEnAjouteAucun(): void
    {
        $dansLePanier = $this->produit();
        $absent = $this->produit(['name' => 'Intrus']);
        $this->ajouterAuPanier($dansLePanier, 1);

        $this->actionLive('/fr/panier', 'CartLiveComponent', '', updated: ['quantities.'.$absent->getId()->toRfc4122() => 2]);

        self::assertStringNotContainsString('Intrus', $this->client->getResponse()->getContent());
    }

    public function testAjoutAvecQuantiteNulleOuNegativeAjouteUnExemplaire(): void
    {
        foreach ([0, -5] as $saisie) {
            $p = $this->produit();
            $this->actionLive('/fr/produit/'.$p->getId()->toRfc4122(), 'AddToCartButtonComponent', 'add', updated: ['quantity' => $saisie]);
            self::assertResponseIsSuccessful();
            $this->client->request('GET', '/fr/panier');
            self::assertSame('1', $this->quantiteAffichee(), sprintf('La quantité %d doit être ramenée à 1.', $saisie));
            $this->actionLive('/fr/panier', 'CartLiveComponent', 'clear');
        }
    }

    public function testAjoutDUnProduitDepublieDepuisUnePageDejaAfficheeEstRefuse(): void
    {
        $p = $this->produit();
        $crawler = $this->client->request('GET', '/fr/produit/'.$p->getId()->toRfc4122());
        $props = $crawler->filter('[data-live-name-value="AddToCartButtonComponent"]')->first()->attr('data-live-props-value');
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET is_published = 0 WHERE id = ?', [$p->getId()->toBinary()]);

        $this->client->request(
            'POST',
            '/fr/_components/AddToCartButtonComponent/add',
            ['data' => json_encode(['props' => json_decode($props, true), 'updated' => ['quantity' => 1], 'args' => []])],
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/vnd.live-component+html'],
        );

        self::assertStringContainsString('plus disponible', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/fr/panier');
        self::assertTrue($this->panierVide(), 'Aucun produit dépublié ne doit entrer dans le panier.');
    }

    public function testAjoutDUnProduitEpuiseDepuisUnePageDejaAfficheeEstRefuse(): void
    {
        $p = $this->produit(['stock' => 1]);
        $crawler = $this->client->request('GET', '/fr/produit/'.$p->getId()->toRfc4122());
        $props = $crawler->filter('[data-live-name-value="AddToCartButtonComponent"]')->first()->attr('data-live-props-value');
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET stock = 0 WHERE id = ?', [$p->getId()->toBinary()]);

        $this->client->request(
            'POST',
            '/fr/_components/AddToCartButtonComponent/add',
            ['data' => json_encode(['props' => json_decode($props, true), 'updated' => ['quantity' => 1], 'args' => []])],
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/vnd.live-component+html'],
        );

        self::assertStringContainsString('plus disponible', $this->client->getResponse()->getContent());
    }

    public function testProduitSupprimeApresAjoutNeCasseNiLaPageNiLeCompteur(): void
    {
        $p = $this->produit();
        $this->ajouterAuPanier($p, 2);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('DELETE FROM product WHERE id = ?', [$p->getId()->toBinary()]);

        $this->client->request('GET', '/fr/panier');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.cart', 'Votre panier est vide');
        self::assertSelectorNotExists('.cart-count');
    }

    public function testLeTotalAfficheEstLaSommeExacteEnCentimes(): void
    {
        $a = $this->produit(['priceInCents' => 1999]);
        $b = $this->produit(['priceInCents' => 1]);
        $this->ajouterAuPanier($a, 3);
        $this->ajouterAuPanier($b, 1);

        $this->client->request('GET', '/fr/panier');

        $attendu = self::getContainer()->get(PriceFormatter::class)->format(5998);
        self::assertSelectorTextContains('.cart-total', $attendu, 'Total attendu : 3 × 19,99 € + 0,01 € = 59,98 €.');
    }

    public function testLePanierEstIsoleParSession(): void
    {
        $p = $this->produit();
        $this->ajouterAuPanier($p, 2);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/fr/panier');

        self::assertSelectorTextContains('.cart', 'Votre panier est vide', 'Un autre visiteur ne doit pas voir ce panier.');
    }
}
