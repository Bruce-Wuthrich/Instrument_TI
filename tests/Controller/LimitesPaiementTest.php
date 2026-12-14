<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Tests\Support\ActionLiveTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Interrupteur du paiement factice et limiteurs de débit de POST /commande et POST /paiement/*. */
final class LimitesPaiementTest extends WebTestCase
{
    use ActionLiveTrait;
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function tearDown(): void
    {
        // Retour à la valeur par défaut de .env (le test d'interrupteur la force à 0).
        $_SERVER['APP_FAKE_PAYMENT_ENABLED'] = $_ENV['APP_FAKE_PAYMENT_ENABLED'] = '1';
        parent::tearDown();
    }

    private function demarrer(string $ip = '10.1.1.1'): void
    {
        $this->client = static::createClient();
        $this->client->setServerParameter('REMOTE_ADDR', $ip);
    }

    private function commande(User $user): Order
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => 1999]);

        return OrderFactory::createOne(['customer' => $user, 'lines' => [[$produit, 1]]]);
    }

    private function statut(Order $order): string
    {
        return (string) self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    public function testInterrupteurDesactiveRenvoie404SurLesRoutesDePaiement(): void
    {
        $_SERVER['APP_FAKE_PAYMENT_ENABLED'] = $_ENV['APP_FAKE_PAYMENT_ENABLED'] = '0';
        $this->demarrer();
        $user = UserFactory::createOne();
        $order = $this->commande($user);
        $this->client->loginUser($user);
        $id = $order->getId()->toRfc4122();

        $this->client->request('GET', '/fr/paiement/'.$id);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/fr/paiement/'.$id.'/succes', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('pending_payment', $this->statut($order));

        // Le récapitulatif n'envoie plus vers la passerelle : message clair à la place du bouton « Payer ».
        $crawler = $this->client->request('GET', '/fr/commande/'.$id);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action$="/paiement"] button'));
        self::assertSelectorTextContains('body', 'Le paiement en ligne n\'est pas disponible');
    }

    public function testInterrupteurActifParDefaut(): void
    {
        $this->demarrer();
        $user = UserFactory::createOne();
        $order = $this->commande($user);
        $this->client->loginUser($user);

        $this->client->request('GET', '/fr/paiement/'.$order->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
    }

    public function testLimiteurDePaiementRenvoie429SansEffetDeBordEtParUtilisateur(): void
    {
        $this->demarrer();
        $user = UserFactory::createOne();
        $autre = UserFactory::createOne();
        $order = $this->commande($user);
        $this->client->loginUser($user);
        $id = $order->getId()->toRfc4122();

        $crawler = $this->client->request('GET', '/fr/paiement/'.$id);
        $jeton = $crawler->selectButton('Simuler succès')->form()->get('_token')->getValue();

        for ($i = 0; $i < 10; ++$i) {
            $this->client->request('POST', '/fr/paiement/'.$id.'/succes', ['_token' => 'invalide']);
            self::assertResponseRedirects();
        }

        $this->client->request('POST', '/fr/paiement/'.$id.'/succes', ['_token' => $jeton]);
        self::assertResponseStatusCodeSame(429);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        self::assertSame('pending_payment', $this->statut($order), 'Une requête limitée ne doit rien payer.');
        self::assertEmailCount(0);

        // Un autre utilisateur, même IP, n'est pas affecté.
        $autreCommande = $this->commande($autre);
        $this->client->loginUser($autre);
        $crawler = $this->client->request('GET', '/fr/paiement/'.$autreCommande->getId()->toRfc4122());
        $jetonAutre = $crawler->selectButton('Simuler succès')->form()->get('_token')->getValue();
        $this->client->request('POST', '/fr/paiement/'.$autreCommande->getId()->toRfc4122().'/succes', ['_token' => $jetonAutre]);
        self::assertResponseRedirects();
        self::assertSame('paid', $this->statut($autreCommande));
    }

    public function testLimiteurDeCommandeRenvoie429SansCreerDeCommande(): void
    {
        $this->demarrer('10.2.2.2');
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $this->ajouterAuPanier(ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => 1999]));

        $crawler = $this->client->request('GET', '/fr/commande');
        $empreinte = $crawler->filter('input[name="checkout[cartFingerprint]"]')->attr('value');
        $adresse = ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'company' => '', 'street' => '1 rue du Violon', 'streetComplement' => '', 'postalCode' => '75001', 'city' => 'Paris', 'countryCode' => 'FR', 'phone' => ''];

        // Dix soumissions invalides (jeton CSRF faux) consomment le quota sans créer de commande.
        for ($i = 0; $i < 10; ++$i) {
            $this->client->request('POST', '/fr/commande', ['checkout' => ['_token' => 'faux', 'shipping' => $adresse, 'billingSameAsShipping' => '1', 'billing' => $adresse, 'cartFingerprint' => $empreinte]]);
            self::assertResponseStatusCodeSame(422);
        }

        $this->client->request('POST', '/fr/commande', ['checkout' => ['_token' => 'csrf-token', 'shipping' => $adresse, 'billingSameAsShipping' => '1', 'billing' => $adresse, 'cartFingerprint' => $empreinte]]);
        self::assertResponseStatusCodeSame(429);
        $em = self::getContainer()->get('doctrine')->getManager();
        self::assertSame(0, $em->getRepository(Order::class)->count([]));

        // Un autre utilisateur depuis la même IP peut toujours consulter son formulaire (GET non limité).
        $this->client->loginUser(UserFactory::createOne());
        $this->client->request('GET', '/fr/commande');
        self::assertResponseIsSuccessful();
    }
}
