<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Retour de Stripe Checkout sur la page de la commande (ADR 0010, §11, D8) : `?payment=return|cancelled` n'affiche
 * qu'un bandeau, sans jamais appliquer ni modifier quoi que ce soit (seul le webhook signé confirme un paiement).
 */
final class CheckoutReturnTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    /** @return array{Order, User} */
    private function commandeDuClient(string $locale = 'fr'): array
    {
        $user = UserFactory::createOne();
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => 1999]);
        $order = OrderFactory::createOne(['customer' => $user, 'locale' => $locale, 'lines' => [[$produit, 2]]]);
        $this->client->loginUser($user);

        return [$order, $user];
    }

    private function etat(Order $order): array
    {
        $c = self::getContainer()->get('doctrine')->getConnection();

        return [
            'status' => $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'reference' => $c->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'provider' => $c->fetchOne('SELECT payment_provider FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'stock' => $c->fetchOne('SELECT stock FROM product'),
        ];
    }

    private function traduire(string $cle, string $locale): string
    {
        $texte = self::getContainer()->get(TranslatorInterface::class)->trans($cle, [], null, $locale);
        self::assertNotSame($cle, $texte, 'La clé « '.$cle.' » doit être traduite en « '.$locale.' ».');

        return $texte;
    }

    public function testRetourAfficheLeBandeauDeConfirmationEtUnLienActualiserSansAppliquerLePaiement(): void
    {
        [$order] = $this->commandeDuClient();
        $avant = $this->etat($order);

        $crawler = $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment=return');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-info', 'Paiement en cours de confirmation');
        $lien = $crawler->filter('.flash-info a');
        self::assertCount(1, $lien, 'Un lien « Actualiser » doit être proposé.');
        self::assertSame('Actualiser', trim($lien->text()));
        self::assertSame('/fr/commande/'.$order->getId()->toRfc4122(), $lien->attr('href'), 'Le lien recharge la page sans le paramètre.');
        self::assertSelectorNotExists('.flash-warning', 'Pas de bandeau « non finalisé » au retour.');
        self::assertSame($avant, $this->etat($order), 'Le retour ne doit rien appliquer : seul le webhook confirme.');
        self::assertSame('pending_payment', $avant['status']);
        self::assertEmailCount(0);
    }

    public function testRetourSansJavaScriptNiRafraichissementAutomatique(): void
    {
        [$order] = $this->commandeDuClient();

        $crawler = $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment=return');

        self::assertCount(0, $crawler->filter('meta[http-equiv="refresh"]'), 'Aucun rafraîchissement automatique (accessibilité, CSP).');
        self::assertFalse($this->client->getResponse()->headers->has('Refresh'));
        self::assertCount(0, $crawler->filter('.flash-info script, .flash-info [onclick]'));
    }

    public function testAbandonSurLaPageStripeAfficheLeBandeauNonFinalise(): void
    {
        [$order] = $this->commandeDuClient();
        $avant = $this->etat($order);

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment=cancelled');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', 'Paiement non finalisé');
        self::assertSelectorNotExists('.flash-info', 'Pas de bandeau de confirmation à l\'abandon.');
        self::assertSame($avant, $this->etat($order), 'Revenir sans payer n\'annule ni ne modifie la commande.');
        self::assertSelectorExists('form[data-turbo="false"] button.button', 'La commande reste payable.');
    }

    /** @return iterable<string, array{string}> */
    public static function valeursInconnues(): iterable
    {
        yield 'valeur quelconque' => ['hack'];
        yield 'casse différente' => ['RETURN'];
        yield 'vide' => [''];
        yield 'balise' => ['<script>alert(1)</script>'];
        yield 'succès' => ['success'];
        yield 'paid' => ['paid'];
    }

    #[DataProvider('valeursInconnues')]
    public function testValeurInconnueEstIgnoree(string $valeur): void
    {
        [$order] = $this->commandeDuClient();
        $avant = $this->etat($order);

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment='.rawurlencode($valeur));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.flash-info', 'Aucun bandeau pour la valeur « '.$valeur.' ».');
        self::assertSelectorNotExists('.flash-warning');
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());
        self::assertSame($avant, $this->etat($order));
    }

    public function testCommandePayeeAfficheeNormalementSansBandeau(): void
    {
        $user = UserFactory::createOne();
        $order = OrderFactory::new()->paid()->create(['customer' => $user]);
        $this->client->loginUser($user);

        foreach (['return', 'cancelled'] as $valeur) {
            $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment='.$valeur);

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', 'Payée');
            self::assertSelectorNotExists('.flash-info', 'Pas de bandeau « en cours de confirmation » pour une commande déjà payée.');
            self::assertSelectorNotExists('.flash-warning');
            self::assertSelectorNotExists('form[data-turbo="false"] button.button', 'Plus de bouton Payer.');
        }
    }

    public function testCommandeAnnuleeNAfficheAucunBandeau(): void
    {
        $user = UserFactory::createOne();
        $order = OrderFactory::new()->cancelled()->create(['customer' => $user]);
        $this->client->loginUser($user);

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment=return');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.flash-info');
        self::assertSelectorTextContains('body', 'Annulée');
    }

    /** @return iterable<string, array{string, string}> */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr', 'commande'];
        yield 'en' => ['en', 'order'];
        yield 'es' => ['es', 'pedido'];
        yield 'nl' => ['nl', 'bestelling'];
    }

    #[DataProvider('langues')]
    public function testBandeauxTraduitsDansLesQuatreLangues(string $locale, string $segment): void
    {
        [$order] = $this->commandeDuClient($locale);
        $id = $order->getId()->toRfc4122();

        $crawler = $this->client->request('GET', sprintf('/%s/%s/%s?payment=return', $locale, $segment, $id));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($this->traduire('order.payment.confirming', $locale), $crawler->filter('.flash-info')->text());
        self::assertSame($this->traduire('order.payment.refresh', $locale), trim($crawler->filter('.flash-info a')->text()));
        self::assertSame(sprintf('/%s/%s/%s', $locale, $segment, $id), $crawler->filter('.flash-info a')->attr('href'));

        $this->client->request('GET', sprintf('/%s/%s/%s?payment=cancelled', $locale, $segment, $id));
        self::assertSelectorTextContains('.flash-warning', $this->traduire('order.payment.not_completed', $locale));
    }

    public function testLeRetourDUneCommandeDUnAutreClientRenvoie404(): void
    {
        [$order] = $this->commandeDuClient();
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122().'?payment=return');

        self::assertResponseStatusCodeSame(404);
    }
}
