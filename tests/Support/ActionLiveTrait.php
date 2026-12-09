<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Product;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Appelle les actions des composants Live comme le ferait le JavaScript (sans `fetch()` manuel
 * dans l'application). Exige une propriété `$client` de type `KernelBrowser` dans la classe de test.
 */
trait ActionLiveTrait
{
    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $updated
     */
    private function actionLive(string $pageUrl, string $composant, string $action, array $args = [], array $updated = [], ?array $enTetes = null, ?array $props = null): Crawler
    {
        $crawler = $this->client->request('GET', $pageUrl);
        $noeud = $crawler->filter(sprintf('[data-controller~="live"][data-live-name-value="%s"]', $composant))->first();
        self::assertCount(1, $noeud, sprintf('Composant %s introuvable sur %s.', $composant, $pageUrl));

        $propsHtml = json_decode($noeud->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        // L'URL Live porte la langue de la page : on la lit dans l'attribut généré (ADR 0006).
        $urlLive = (string) $noeud->attr('data-live-url-value');
        $url = rtrim((string) parse_url($urlLive, PHP_URL_PATH), '/').($action ? '/'.$action : '');
        $enTetes ??= [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/vnd.live-component+html',
        ];

        $body = ['props' => $props ?? $propsHtml, 'updated' => $updated, 'args' => $args];

        return $this->client->request('POST', $url, ['data' => json_encode($body, JSON_THROW_ON_ERROR)], [], $enTetes);
    }

    /** Ajoute `$quantite` exemplaires du produit au panier de session du client. */
    private function ajouterAuPanier(Product $produit, int $quantite = 1): void
    {
        $this->actionLive('/fr/produit/'.$produit->getId()->toRfc4122(), 'AddToCartButtonComponent', 'add', updated: ['quantity' => $quantite]);
        self::assertResponseIsSuccessful('L\'ajout au panier doit réussir.');
    }
}
