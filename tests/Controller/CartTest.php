<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Product;
use App\Factory\ProductFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CartTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function produit(array $extra = []): Product
    {
        return ProductFactory::createOne($extra + ['priceInCents' => 1999, 'stock' => 5]);
    }

    /**
     * Appelle une action Live comme le ferait le JavaScript : props extraites du HTML du composant.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $updated
     */
    private function actionLive(string $pageUrl, string $composant, string $action, array $args = [], array $updated = [], ?array $enTetes = null, ?array $props = null): Crawler
    {
        $crawler = $this->client->request('GET', $pageUrl);
        $noeud = $crawler->filter(sprintf('[data-controller~="live"][data-live-name-value="%s"]', $composant))->first();
        self::assertCount(1, $noeud, sprintf('Composant %s introuvable sur %s.', $composant, $pageUrl));

        $propsHtml = json_decode($noeud->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        $url = '/_components/'.$composant.($action ? '/'.$action : '');
        $enTetes ??= [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/vnd.live-component+html',
        ];

        $body = ['props' => $props ?? $propsHtml, 'updated' => $updated, 'args' => $args];
        return $this->client->request('POST', $url, ['data' => json_encode($body, JSON_THROW_ON_ERROR)], [], $enTetes);
    }

    public function testPanierVideAccessibleEnAnonyme(): void
    {
        $this->client->request('GET', '/panier');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.cart', 'Votre panier est vide', 'Le message de panier vide doit s\'afficher.');
    }

    public function testFicheProduitContientLeBoutonAjout(): void
    {
        $p = $this->produit();

        $this->client->request('GET', '/produit/'.$p->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.add-to-cart button[data-live-action-param="add"]');
        self::assertSelectorTextContains('.add-to-cart', 'Ajouter au panier');
    }

    public function testProduitEnRuptureAfficheBoutonDesactive(): void
    {
        $p = $this->produit(['stock' => 0]);

        $this->client->request('GET', '/produit/'.$p->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.add-to-cart', 'Rupture de stock');
        self::assertSelectorExists('.add-to-cart button[disabled]', 'Le bouton doit être désactivé.');
        self::assertSelectorNotExists('.add-to-cart button[data-live-action-param="add"]');
    }

    public function testParcoursAjoutCompteurEtPagePanier(): void
    {
        $p = $this->produit(['name' => 'Violon parcours', 'priceInCents' => 1999]);
        $url = '/produit/'.$p->getId()->toRfc4122();

        // le champ quantité est lié au prop writable : on l'envoie comme le ferait le navigateur
        $this->actionLive($url, 'AddToCartButtonComponent', 'add', updated: ['quantity' => 3], props: null);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ajouté(s) au panier', $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/panier');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Violon parcours', $crawler->filter('.cart-table')->text());
        self::assertStringContainsString(
            '3',
            $crawler->filter('.cart-qty input')->attr('value'),
            'La quantité affichée doit être 3.',
        );
        $attendu = 3 * 1999; // 5997 centimes
        $formate = self::getContainer()->get(\App\Service\PriceFormatter::class)->format($attendu);
        self::assertStringContainsString($formate, $crawler->filter('.cart-total')->text(), 'Le total doit valoir 3 x 19,99 EUR.');
        self::assertStringContainsString('3', $crawler->filter('.cart-count')->text(), 'Le compteur de l\'en-tête doit afficher 3.');
    }

    public function testAjoutAuDelaDuStockEstPlafonne(): void
    {
        $p = $this->produit(['stock' => 2]);

        $this->actionLive('/produit/'.$p->getId()->toRfc4122(), 'AddToCartButtonComponent', 'add', updated: ['quantity' => 9]);

        self::assertStringContainsString('stock disponible atteint', $this->client->getResponse()->getContent());
        $crawler = $this->client->request('GET', '/panier');
        self::assertSame('2', $crawler->filter('.cart-qty input')->attr('value'));
    }

    private function remplirPanier(Product $p, int $quantite): void
    {
        $this->actionLive('/produit/'.$p->getId()->toRfc4122(), 'AddToCartButtonComponent', 'add', updated: ['quantity' => $quantite]);
        self::assertResponseIsSuccessful();
    }

    public function testIncrementerEtDecrementer(): void
    {
        $p = $this->produit();
        $id = $p->getId()->toRfc4122();
        $this->remplirPanier($p, 2);

        $this->actionLive('/panier', 'CartLiveComponent', 'increment', ['id' => $id]);
        self::assertResponseIsSuccessful();
        self::assertSame('3', $this->client->getCrawler()->filter('.cart-qty input')->attr('value'));

        $this->actionLive('/panier', 'CartLiveComponent', 'decrement', ['id' => $id]);
        self::assertSame('2', $this->client->getCrawler()->filter('.cart-qty input')->attr('value'));
    }

    public function testIncrementerAuStockMaximalAffichePrevention(): void
    {
        $p = $this->produit(['stock' => 2]);
        $this->remplirPanier($p, 2);

        $this->actionLive('/panier', 'CartLiveComponent', 'increment', ['id' => $p->getId()->toRfc4122()]);

        self::assertStringContainsString('Stock maximal atteint', $this->client->getResponse()->getContent());
        self::assertSame('2', $this->client->getCrawler()->filter('.cart-qty input')->attr('value'));
    }

    public function testDecrementerALUnSupprimeLaLigne(): void
    {
        $p = $this->produit();
        $this->remplirPanier($p, 1);

        $this->actionLive('/panier', 'CartLiveComponent', 'decrement', ['id' => $p->getId()->toRfc4122()]);

        self::assertStringContainsString('Votre panier est vide', $this->client->getResponse()->getContent());
    }

    public function testSaisieDirecteDeLaQuantite(): void
    {
        $p = $this->produit(['stock' => 4]);
        $id = $p->getId()->toRfc4122();
        $this->remplirPanier($p, 1);

        $this->actionLive('/panier', 'CartLiveComponent', '', updated: ['quantities.'.$id => 3]);
        self::assertResponseIsSuccessful();
        self::assertSame('3', $this->client->getCrawler()->filter('.cart-qty input')->attr('value'));

        $this->actionLive('/panier', 'CartLiveComponent', '', updated: ['quantities.'.$id => 50]);
        self::assertSame('4', $this->client->getCrawler()->filter('.cart-qty input')->attr('value'), 'La saisie doit être plafonnée au stock.');
    }

    public function testSupprimerUneLigne(): void
    {
        $a = $this->produit(['name' => 'Ligne A']);
        $b = $this->produit(['name' => 'Ligne B']);
        $this->remplirPanier($a, 1);
        $this->remplirPanier($b, 1);

        $this->actionLive('/panier', 'CartLiveComponent', 'remove', ['id' => $a->getId()->toRfc4122()]);

        $contenu = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Ligne A', $contenu);
        self::assertStringContainsString('Ligne B', $contenu);
    }

    public function testViderLePanier(): void
    {
        $this->remplirPanier($this->produit(), 2);

        $this->actionLive('/panier', 'CartLiveComponent', 'clear');

        self::assertStringContainsString('Votre panier est vide', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/panier');
        self::assertSelectorTextContains('.cart', 'Votre panier est vide');
        self::assertSelectorNotExists('.cart-count');
    }

    public function testProduitDepublieApresAjoutEstRetireAvecNotice(): void
    {
        $p = $this->produit();
        $this->remplirPanier($p, 1);
        $this->client->disableReboot();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->createQuery('UPDATE '.Product::class.' p SET p.isPublished = false')->execute();

        $this->client->request('GET', '/panier');

        self::assertSelectorTextContains('.cart', 'Votre panier est vide');
        self::assertSelectorExists('.flash-warning', 'Une notice doit expliquer le retrait.');
    }

    public function testChangementDuProductIdRefuse(): void
    {
        $p = $this->produit();
        $autre = $this->produit(['name' => 'Autre produit']);

        $this->actionLive(
            '/produit/'.$p->getId()->toRfc4122(),
            'AddToCartButtonComponent',
            'add',
            updated: ['productId' => $autre->getId()->toRfc4122()],
        );

        self::assertResponseStatusCodeSame(400, 'Modifier une prop non writable doit être refusé.');
        $this->client->request('GET', '/panier');
        self::assertSelectorTextContains('.cart', 'Votre panier est vide', 'Rien ne doit avoir été ajouté.');
    }

    public function testPropsFalsifieesRefusees(): void
    {
        $p = $this->produit();
        $autre = $this->produit();
        $crawler = $this->client->request('GET', '/produit/'.$p->getId()->toRfc4122());
        $noeud = $crawler->filter('[data-live-name-value="AddToCartButtonComponent"]')->first();
        $props = json_decode($noeud->attr('data-live-props-value'), true);
        $props['productId'] = $autre->getId()->toRfc4122(); // checksum alors invalide

        $this->actionLive('/produit/'.$p->getId()->toRfc4122(), 'AddToCartButtonComponent', 'add', props: $props);

        self::assertResponseStatusCodeSame(400, 'Un checksum invalide doit être rejeté.');
    }

    public function testActionLiveSansEnTetesRequisNEstPasUneRequeteLive(): void
    {
        // En environnement de test, UX Live désactive la vérification (client de test) : on instancie donc
        // l'abonné en mode production (testMode = false) pour vérifier la garde anti-CSRF inter-origines.
        $abonne = new \Symfony\UX\LiveComponent\EventListener\LiveComponentSubscriber(new \Symfony\Component\DependencyInjection\Container());
        $garde = new \ReflectionMethod($abonne, 'isLiveComponentRequest');

        $sansEnTete = new \Symfony\Component\HttpFoundation\Request();
        $sansEnTete->attributes->set('_live_component', 'AddToCartButtonComponent');
        $sansEnTete->headers->set('Accept', 'application/vnd.live-component+html');
        self::assertFalse($garde->invoke($abonne, $sansEnTete), 'Sans X-Requested-With, la requête doit être refusée.');

        $sansAccept = new \Symfony\Component\HttpFoundation\Request();
        $sansAccept->attributes->set('_live_component', 'AddToCartButtonComponent');
        $sansAccept->headers->set('X-Requested-With', 'XMLHttpRequest');
        self::assertFalse($garde->invoke($abonne, $sansAccept), 'Sans Accept Live, la requête doit être refusée.');

        $complete = new \Symfony\Component\HttpFoundation\Request();
        $complete->attributes->set('_live_component', 'AddToCartButtonComponent');
        $complete->headers->set('X-Requested-With', 'XMLHttpRequest');
        $complete->headers->set('Accept', 'application/vnd.live-component+html');
        self::assertTrue($garde->invoke($abonne, $complete), 'Avec les deux en-têtes, la requête est acceptée.');
    }

    public function testActionLiveEnGetRefusee(): void
    {
        $p = $this->produit();
        $this->client->request('GET', '/_components/AddToCartButtonComponent/add', [], [], [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/vnd.live-component+html',
        ]);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), 'Une action en GET doit être refusée.');
    }
}
