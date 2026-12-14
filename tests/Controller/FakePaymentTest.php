<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Service\PriceFormatter;
use App\Tests\Support\ActionLiveTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class FakePaymentTest extends WebTestCase
{
    use ActionLiveTrait;
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
    }

    /** @return array{Order, Product, User} */
    private function commandeDuClient(int $stock = 10, int $quantite = 2): array
    {
        $user = UserFactory::createOne(['email' => 'client@paiement.test', 'firstName' => 'Ada']);
        $produit = ProductFactory::createOne(['stock' => $stock, 'isPublished' => true, 'priceInCents' => 1999, 'name' => 'Violon payé']);
        $order = OrderFactory::createOne(['customer' => $user, 'lines' => [[$produit, $quantite]]]);
        $this->client->loginUser($user);

        return [$order, $produit, $user];
    }

    private function id(Order $order): string
    {
        return $order->getId()->toRfc4122();
    }

    private function etat(Order $order, Product $produit): array
    {
        $c = self::getContainer()->get('doctrine')->getConnection();

        return [
            'status' => $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'reference' => $c->fetchOne('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'stock' => (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]),
        ];
    }

    private function cliquer(Order $order, string $libelle): void
    {
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton($libelle)->form());
    }

    public function testParcoursCompletPanierCommandePaiementSucces(): void
    {
        $user = UserFactory::createOne(['email' => 'parcours@paiement.test', 'firstName' => 'Grace']);
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true, 'priceInCents' => 1999, 'name' => 'Violon parcours']);
        $this->client->loginUser($user);
        $this->ajouterAuPanier($produit, 2);

        $crawler = $this->client->request('GET', '/fr/commande');
        $empreinte = $crawler->filter('input[name="checkout[cartFingerprint]"]')->attr('value');
        $adresse = ['firstName' => 'Grace', 'lastName' => 'Hopper', 'company' => '', 'street' => '1 rue du Violon', 'streetComplement' => '', 'postalCode' => '75001', 'city' => 'Paris', 'countryCode' => 'FR', 'phone' => ''];
        $this->client->request('POST', '/fr/commande', ['checkout' => ['_token' => 'csrf-token', 'shipping' => $adresse, 'billingSameAsShipping' => '1', 'billing' => $adresse, 'cartFingerprint' => $empreinte]]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('form[data-turbo="false"] button.button', 'Le bouton Payer (formulaire POST, sans Turbo) doit être proposé.');
        $this->client->submitForm('Payer');
        self::assertResponseStatusCodeSame(303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Banque Factice');

        $this->client->submitForm('Simuler succès');

        self::assertResponseRedirects();
        // Les événements d'email sont propres à la requête : à lire avant de suivre la redirection.
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Paiement accepté');
        self::assertStringContainsString('Payée', $crawler->filter('body')->text(), 'Le statut payé doit être affiché.');
        $em = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $order = $em->getRepository(Order::class)->findOneBy([]);
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertNotNull($order->getPaidAt());
        self::assertSame(3, $em->getConnection()->fetchOne('SELECT stock FROM product') + 0, 'Le stock doit passer de 5 à 3 en base.');

        self::assertEmailAddressContains($email, 'to', 'parcours@paiement.test');
        self::assertEmailSubjectContains($email, 'Confirmation de votre commande');
        self::assertEmailHtmlBodyContains($email, 'Violon parcours');
        $total = self::getContainer()->get(PriceFormatter::class)->format(2 * 1999);
        self::assertEmailHtmlBodyContains($email, htmlspecialchars($total, ENT_QUOTES | ENT_SUBSTITUTE));
        self::assertEmailHtmlBodyContains($email, (string) $order->getPaymentReference());
    }

    public function testSuccesSimuleSurCommandeFactory(): void
    {
        [$order, $produit] = $this->commandeDuClient(10, 2);

        $this->cliquer($order, 'Simuler succès');

        self::assertResponseRedirects('/fr/commande/'.$this->id($order), null);
        self::assertEmailCount(1);
        $etat = $this->etat($order, $produit);
        self::assertSame('paid', $etat['status']);
        self::assertSame(8, $etat['stock']);
    }

    public function testEchecAfficheLeMessageEtNeChangeRien(): void
    {
        [$order, $produit] = $this->commandeDuClient();

        $this->cliquer($order, 'Simuler échec (fonds insuffisants)');

        self::assertResponseRedirects();
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Paiement refusé : fonds insuffisants.');
        $etat = $this->etat($order, $produit);
        self::assertSame('pending_payment', $etat['status']);
        self::assertNull($etat['reference']);
        self::assertSame(10, $etat['stock']);
        self::assertSelectorExists('form[action$="/paiement"] button.button', 'La commande doit rester payable.');
    }

    public function testAbandonAnnuleLaCommande(): void
    {
        [$order, $produit] = $this->commandeDuClient();

        $this->cliquer($order, 'Simuler abandon');

        self::assertResponseRedirects();
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-warning', 'Paiement abandonné');
        self::assertSame('cancelled', $this->etat($order, $produit)['status']);
        self::assertSame(10, $this->etat($order, $produit)['stock']);
    }

    public function testJetonCsrfInvalideNeChangeRien(): void
    {
        [$order, $produit] = $this->commandeDuClient();

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/succes', ['_token' => 'falsifie']);

        self::assertResponseRedirects('/fr/paiement/'.$this->id($order));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Jeton de sécurité invalide');
        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
        self::assertSame(10, $this->etat($order, $produit)['stock']);
    }

    public function testJetonSansTokenNeChangeRien(): void
    {
        [$order, $produit] = $this->commandeDuClient();

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/abandon');

        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
    }

    public function testJetonDUneAutreIssueEstRefuse(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $tokenAbandon = $crawler->selectButton('Simuler abandon')->form()->get('_token')->getValue();

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/succes', ['_token' => $tokenAbandon]);

        self::assertSame('pending_payment', $this->etat($order, $produit)['status'], 'Le jeton d\'une issue ne doit pas valider une autre issue.');
        self::assertEmailCount(0);
    }

    public function testNonProprietaireRecoit404SurGetEtPost(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/succes', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
    }

    public function testAdministrateurNonProprietaireNePeutPasPayer(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $this->client->loginUser(UserFactory::new()->admin()->create());

        $this->client->request('GET', '/fr/paiement/'.$this->id($order));

        self::assertResponseRedirects('/fr/commande/'.$this->id($order), null, 'L\'admin peut consulter mais pas payer.');
        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
    }

    public function testAnonymeRedirigeVersLaConnexion(): void
    {
        $order = OrderFactory::createOne();
        $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        self::assertResponseRedirects('/fr/connexion');

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/succes');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testCommandePayeeRedirigeVersLeRecapitulatif(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $this->cliquer($order, 'Simuler succès');

        $this->client->request('GET', '/fr/paiement/'.$this->id($order));

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-info', 'n\'est plus en attente de paiement');
        self::assertSame(8, $this->etat($order, $produit)['stock']);
    }

    public function testRejeuDuPostDeSuccesNeDecrementePasDeuxFoisNiNEnvoieDeSecondEmail(): void
    {
        [$order, $produit] = $this->commandeDuClient(10, 2);
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $form = $crawler->selectButton('Simuler succès')->form();
        $this->client->submit($form);
        self::assertEmailCount(1);
        $reference = $this->etat($order, $produit)['reference'];

        $this->client->submit($form);

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
        self::assertEmailCount(0, message: 'Le rejeu ne doit envoyer aucun second email.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-info', 'n\'est plus en attente de paiement');
        self::assertSame(8, $this->etat($order, $produit)['stock'], 'Pas de double décrément.');
        self::assertSame($reference, $this->etat($order, $produit)['reference']);
    }

    public function testCommandeAnnuleeNePeutPlusEtrePayee(): void
    {
        $user = UserFactory::createOne();
        $order = OrderFactory::new()->cancelled()->create(['customer' => $user]);
        $this->client->loginUser($user);

        $this->client->request('GET', '/fr/paiement/'.$this->id($order));

        self::assertResponseRedirects('/fr/commande/'.$this->id($order));
    }

    public function testStockEpuiseEntreTempsRenvoieALaPasserelleAvecMessage(): void
    {
        [$order, $produit] = $this->commandeDuClient(10, 3);
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $form = $crawler->selectButton('Simuler succès')->form();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET stock = 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $this->client->submit($form);

        self::assertResponseRedirects('/fr/paiement/'.$this->id($order));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorExists('.flash-error', 'Le motif de blocage doit être affiché.');
        $etat = $this->etat($order, $produit);
        self::assertSame('pending_payment', $etat['status']);
        self::assertSame(1, $etat['stock']);
    }

    public function testBoutonPayerVisibleSeulementPourLeProprietaireEnAttente(): void
    {
        [$order] = $this->commandeDuClient();
        $this->client->request('GET', '/fr/commande/'.$this->id($order));
        self::assertSelectorExists('form[action="/fr/commande/'.$this->id($order).'/paiement"] button.button', 'Le propriétaire voit Payer.');

        $this->client->loginUser(UserFactory::new()->admin()->create());
        $this->client->request('GET', '/fr/commande/'.$this->id($order));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action$="/paiement"]', 'Un admin non propriétaire ne voit pas Payer.');
    }

    public function testBoutonPayerAbsentPourUneCommandePayeeOuAnnulee(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        foreach (['paid', 'cancelled', 'shipped', 'refunded'] as $etat) {
            $order = OrderFactory::new()->$etat()->create(['customer' => $user]);
            $this->client->request('GET', '/fr/commande/'.$this->id($order));
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('form[action$="/paiement"]', sprintf('Pas de bouton Payer pour une commande %s.', $etat));
        }
    }
}
