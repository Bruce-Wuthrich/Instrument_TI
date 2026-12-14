<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Payment\Stripe\StripeApi;
use App\Tests\Support\InMemoryStripeApi;
use App\Tests\Support\StripeWebhookTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Démarrage du paiement avec la passerelle Stripe (ADR 0010, §5) : POST `app_order_pay`, CSRF, voter, redirection 303
 * vers la page hébergée, aucune session créée pour une commande non payable. L'API Stripe est en mémoire (aucun réseau).
 */
final class OrderPaymentStartTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;
    use StripeWebhookTrait;

    private KernelBrowser $client;

    protected function tearDown(): void
    {
        $this->restaurerVariables();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> langue, segment « commande », segment « paiement » */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr', 'commande', 'paiement'];
        yield 'en' => ['en', 'order', 'payment'];
        yield 'es' => ['es', 'pedido', 'pago'];
        yield 'nl' => ['nl', 'bestelling', 'betaling'];
    }

    private function demarrer(bool $stripe = true): void
    {
        if ($stripe) {
            $this->activerPasserelleStripe();
        }
        $this->client = static::createClient();
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
    }

    /** @return array{Order, User} */
    private function commandeConnectee(string $locale = 'fr', int $stock = 10): array
    {
        $user = UserFactory::createOne(['email' => 'client@stripe.test']);
        $produit = ProductFactory::createOne(['stock' => $stock, 'isPublished' => true, 'priceInCents' => 1999, 'name' => 'Violon']);
        $order = OrderFactory::createOne(['customer' => $user, 'locale' => $locale, 'lines' => [[$produit, 2]]]);
        $this->client->loginUser($user);

        return [$order, $user];
    }

    private function api(): InMemoryStripeApi
    {
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);

        return $api;
    }

    private function id(Order $order): string
    {
        return $order->getId()->toRfc4122();
    }

    private function colonne(Order $order, string $colonne): mixed
    {
        $valeur = self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT '.$colonne.' FROM orders WHERE id = ?', [$order->getId()->toBinary()]);

        return false === $valeur ? null : $valeur;
    }

    /** Page de la commande (génère et mémorise en session le jeton CSRF) ; renvoie le jeton du formulaire « Payer ». */
    private function jeton(Order $order, string $locale = 'fr', string $segment = 'commande'): string
    {
        $crawler = $this->client->request('GET', sprintf('/%s/%s/%s', $locale, $segment, $this->id($order)));
        self::assertResponseIsSuccessful();

        return $this->formulairePayer($crawler)->filter('input[name="_token"]')->attr('value') ?? '';
    }

    private function formulairePayer(Crawler $page): Crawler
    {
        $formulaire = $page->filter('form[data-turbo="false"][method="post"]');
        self::assertCount(1, $formulaire, 'Le formulaire « Payer » (POST, data-turbo="false") doit être affiché.');

        return $formulaire;
    }

    private function poster(Order $order, string $jeton, string $locale = 'fr', string $segmentCommande = 'commande', string $segmentPaiement = 'paiement'): void
    {
        $this->client->request('POST', sprintf('/%s/%s/%s/%s', $locale, $segmentCommande, $this->id($order), $segmentPaiement), ['_token' => $jeton]);
    }

    #[DataProvider('langues')]
    public function testLeBoutonPayerEstUnFormulairePostSansTurboEtRedirigeVersStripe(string $locale, string $commande, string $paiement): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee($locale);
        $crawler = $this->client->request('GET', sprintf('/%s/%s/%s', $locale, $commande, $this->id($order)));
        $formulaire = $this->formulairePayer($crawler);
        self::assertSame(sprintf('/%s/%s/%s/%s', $locale, $commande, $this->id($order), $paiement), $formulaire->attr('action'), 'Action traduite vers app_order_pay.');
        self::assertSame('post', $formulaire->attr('method'));
        self::assertSelectorExists('form[data-turbo="false"] button.button');

        $this->client->submit($formulaire->form());

        self::assertResponseStatusCodeSame(303, 'Redirection 303 après le POST.');
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://checkout.stripe.com/c/pay/cs_test_', $location);
        $api = $this->api();
        self::assertCount(1, $api->createdSessions);
        self::assertSame($locale, $api->createdSessions[0]->locale, 'La langue de Checkout est celle de la commande.');
        self::assertStringContainsString(sprintf('/%s/%s/%s?payment=return', $locale, $commande, $this->id($order)), $api->createdSessions[0]->successUrl);
        self::assertSame(basename($location), $this->colonne($order, 'stripe_checkout_session_id'), 'La session doit être enregistrée sur la commande.');
        self::assertSame('pending_payment', $this->colonne($order, 'status'), 'Démarrer un paiement n\'en applique jamais le résultat.');
        self::assertNull($this->colonne($order, 'payment_reference'));
        self::assertEmailCount(0);
    }

    public function testLeMontantEnvoyeAStripeEstLeTotalEnCentimes(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();

        $this->poster($order, $this->jeton($order));

        $requete = $this->api()->createdSessions[0];
        self::assertSame(2 * 1999, $requete->totalInCents());
        self::assertSame(1999, $requete->lines[0]->unitAmountInCents);
        self::assertSame('client@stripe.test', $requete->customerEmail);
    }

    public function testJetonInvalideNeCreeAucuneSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $this->jeton($order);

        $this->poster($order, 'falsifie');

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Jeton de sécurité invalide');
        self::assertCount(0, $this->api()->createdSessions);
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
    }

    public function testJetonAbsentOuDUneAutreCommandeEstRefuse(): void
    {
        $this->demarrer();
        [$order, $user] = $this->commandeConnectee();
        $autre = OrderFactory::createOne(['customer' => $user]);
        $jetonAutre = $this->jeton($autre);

        $this->client->request('POST', '/fr/commande/'.$this->id($order).'/paiement');
        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->poster($order, $jetonAutre);
        self::assertResponseRedirects('/fr/commande/'.$this->id($order));

        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'), 'Le jeton d\'une autre commande ne doit rien valider.');
    }

    public function testCommandeDUnAutreClientRenvoie404SansSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $this->client->loginUser(UserFactory::createOne());

        $this->poster($order, 'x');

        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
        self::assertCount(0, $this->api()->createdSessions);
    }

    public function testUnAdministrateurNonProprietaireNePeutPasPayer(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $this->client->loginUser(UserFactory::new()->admin()->create());

        $this->poster($order, 'x');

        // Il peut consulter la commande (voter VIEW) mais le jeton est invalide ou le paiement refusé : jamais de session.
        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
    }

    public function testAnonymeEstRedirigeVersLaConnexion(): void
    {
        $this->demarrer();
        $order = OrderFactory::createOne();

        $this->client->request('POST', '/fr/commande/'.$this->id($order).'/paiement', ['_token' => 'x']);

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testLaMethodeGetNEstPasAutorisee(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();

        $this->client->request('GET', '/fr/commande/'.$this->id($order).'/paiement');

        self::assertResponseStatusCodeSame(405);
    }

    public function testCommandeExpireeEntreTempsNeCreeAucuneSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $jeton = $this->jeton($order);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE orders SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s'), $order->getId()->toBinary()]);

        $this->poster($order, $jeton);

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'délai de paiement');
        self::assertCount(0, $this->api()->createdSessions);
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
    }

    public function testCommandeDejaPayeeNeCreeAucuneSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $jeton = $this->jeton($order);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement("UPDATE orders SET status = 'paid' WHERE id = ?", [$order->getId()->toBinary()]);

        $this->poster($order, $jeton);

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-info', 'n\'est plus en attente de paiement');
        self::assertCount(0, $this->api()->createdSessions);
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
    }

    public function testStockEpuiseEntreTempsNeCreeAucuneSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee('fr', 10);
        $jeton = $this->jeton($order);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET stock = 1');

        $this->poster($order, $jeton);

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->client->followRedirect();
        self::assertSelectorExists('.flash-error', 'Le motif du blocage (stock) doit être affiché.');
        self::assertSelectorTextContains('.flash-error', 'Stock insuffisant');
        self::assertCount(0, $this->api()->createdSessions, 'Pas de débit suivi d\'un remboursement évident.');
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
        self::assertSame('pending_payment', $this->colonne($order, 'status'), 'La commande reste payable après réapprovisionnement.');
    }

    #[DataProvider('langues')]
    public function testIndisponibiliteDeStripeAfficheLeMessageDansLaLangue(string $locale, string $commande, string $paiement): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee($locale);
        $this->client->disableReboot();
        $jeton = $this->jeton($order, $locale, $commande);
        $this->api()->failNextWithTransient('createCheckoutSession');

        $this->poster($order, $jeton, $locale, $commande, $paiement);

        self::assertResponseRedirects(sprintf('/%s/%s/%s', $locale, $commande, $this->id($order)));
        $this->client->followRedirect();
        $attendu = self::getContainer()->get(TranslatorInterface::class)->trans('payment.unavailable.provider', [], null, $locale);
        self::assertNotSame('payment.unavailable.provider', $attendu);
        self::assertSelectorTextContains('.flash-error', $attendu);
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
        self::assertSame('pending_payment', $this->colonne($order, 'status'));
    }

    public function testLimiteurDeDemarrageRenvoie429SansCreerDeSession(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $jeton = $this->jeton($order);

        for ($i = 0; $i < 10; ++$i) {
            $this->poster($order, 'invalide');
            self::assertResponseRedirects();
        }
        $this->poster($order, $jeton);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'), 'Une requête limitée ne doit rien créer chez Stripe.');
        self::assertCount(0, $this->api()->createdSessions);
    }

    public function testLePaiementEnLigneEstProposeAvecStripeMemeSiLInterrupteurFactifEstCoupe(): void
    {
        $this->definirVariable('APP_FAKE_PAYMENT_ENABLED', '0');
        $this->demarrer();
        [$order] = $this->commandeConnectee();

        $jeton = $this->jeton($order);
        $this->poster($order, $jeton);

        self::assertResponseStatusCodeSame(303);
        self::assertStringStartsWith('https://checkout.stripe.com/', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAvecStripeActifLesRoutesDeLaBanqueFactiveRenvoient404(): void
    {
        $this->demarrer();
        [$order] = $this->commandeConnectee();
        $id = $this->id($order);

        $this->client->request('GET', '/fr/paiement/'.$id);
        self::assertResponseStatusCodeSame(404);

        foreach (['succes', 'echec', 'abandon'] as $issue) {
            $this->client->request('POST', sprintf('/fr/paiement/%s/%s', $id, $issue), ['_token' => 'x']);
            self::assertResponseStatusCodeSame(404, 'Un client ne doit pas pouvoir « simuler » l\'issue « '.$issue.' » avec Stripe actif.');
        }
        self::assertSame('pending_payment', $this->colonne($order, 'status'));
        self::assertNull($this->colonne($order, 'payment_reference'));
    }

    public function testPasserelleFactiveDesactiveeRenvoie404SurLeDemarrage(): void
    {
        $this->demarrer(stripe: false);
        [$order] = $this->commandeConnectee();
        $jeton = $this->jeton($order);
        // Le noyau est redémarré à chaque requête : l'interrupteur est coupé entre la page et le POST.
        $this->definirVariable('APP_FAKE_PAYMENT_ENABLED', '0');

        $this->poster($order, $jeton);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('pending_payment', $this->colonne($order, 'status'));
    }

    public function testAvecLaPasserelleFactiveLeBoutonPayerMeneALaBanqueFactice(): void
    {
        $this->demarrer(stripe: false);
        [$order] = $this->commandeConnectee();

        $this->poster($order, $this->jeton($order));

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/fr/paiement/'.$this->id($order), $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->colonne($order, 'stripe_checkout_session_id'));
    }
}
