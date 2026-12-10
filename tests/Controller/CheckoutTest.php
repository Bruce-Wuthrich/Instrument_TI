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
use App\Tests\Support\ActionLiveTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CheckoutTest extends WebTestCase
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

    private function produit(array $extra = []): Product
    {
        return ProductFactory::createOne($extra + ['priceInCents' => 1999, 'stock' => 10, 'isPublished' => true]);
    }

    private function nombreDeCommandes(): int
    {
        $em = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);

        return (int) $em->createQuery('SELECT COUNT(o) FROM '.Order::class.' o')->getSingleScalarResult();
    }

    private function adresse(array $surcharge = []): array
    {
        return $surcharge + [
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'company' => '',
            'street' => '1 rue du Violon',
            'streetComplement' => '',
            'postalCode' => '75001',
            'city' => 'Paris',
            'countryCode' => 'FR',
            'phone' => '',
        ];
    }

    /** Lit l'empreinte du formulaire affiché. */
    private function empreinte(): string
    {
        $crawler = $this->client->request('GET', '/fr/commande');
        self::assertResponseIsSuccessful();

        return $crawler->filter('input[name="checkout[cartFingerprint]"]')->attr('value');
    }

    /** @param array<string, mixed> $surcharge */
    private function soumettre(array $surcharge = [], ?string $empreinte = null): void
    {
        $empreinte ??= $this->empreinte();
        $donnees = array_replace_recursive([
            '_token' => 'csrf-token',
            'shipping' => $this->adresse(),
            'billingSameAsShipping' => '1',
            'billing' => $this->adresse(),
            'cartFingerprint' => $empreinte,
        ], $surcharge);
        if (array_key_exists('billingSameAsShipping', $surcharge) && null === $surcharge['billingSameAsShipping']) {
            unset($donnees['billingSameAsShipping']);
        }
        $this->client->request('POST', '/fr/commande', ['checkout' => $donnees]);
    }

    private function connecte(?User $user = null): User
    {
        $user ??= UserFactory::createOne();
        $this->client->loginUser($user);

        return $user;
    }

    public function testAnonymeRedirigeVersLaConnexionPuisRetourAvecPanierConserve(): void
    {
        $p = $this->produit(['name' => 'Violon conservé']);
        $user = UserFactory::createOne(['email' => 'ada@test.fr']);
        $this->ajouterAuPanier($p, 2);

        $this->client->request('GET', '/fr/commande');
        self::assertResponseRedirects('/fr/connexion', null, 'Un anonyme doit être renvoyé vers la connexion.');

        $this->client->request('GET', '/fr/connexion');
        $this->client->submitForm('Se connecter', ['_username' => 'ada@test.fr', '_password' => UserFactory::DEMO_PASSWORD]);
        self::assertResponseRedirects();
        self::assertStringEndsWith('/fr/commande', (string) $this->client->getResponse()->headers->get('Location'), 'Le retour doit mener à /commande.');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Violon conservé', $crawler->filter('.cart-table')->text(), 'Le panier doit être conservé après connexion.');
        self::assertSame($user->getId()->toRfc4122(), self::getContainer()->get('doctrine')->getManager()->getRepository(User::class)->findOneBy(['email' => 'ada@test.fr'])->getId()->toRfc4122());
    }

    public function testPanierVideRedirigeVersLePanier(): void
    {
        $this->connecte();

        $this->client->request('GET', '/fr/commande');

        self::assertResponseRedirects('/fr/panier');
    }

    public function testLeFormulaireAffichePrenomEtNomDuClient(): void
    {
        $this->connecte(UserFactory::createOne(['firstName' => 'Julien', 'lastName' => 'Client']));
        $this->ajouterAuPanier($this->produit());

        $this->client->request('GET', '/fr/commande');

        self::assertResponseIsSuccessful();
        self::assertSame('Julien', $this->client->getCrawler()->filter('input[name="checkout[shipping][firstName]"]')->attr('value'));
        self::assertSelectorExists('input[name="checkout[_token]"]');
    }

    public function testSoumissionValideCreeLaCommandeEtAfficheLeRecapitulatif(): void
    {
        $user = $this->connecte();
        $this->ajouterAuPanier($this->produit(['name' => 'Violon récap', 'priceInCents' => 1999]), 3);

        $this->soumettre();

        self::assertResponseRedirects();
        self::assertSame(1, $this->nombreDeCommandes());
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Violon récap', $crawler->filter('.cart-table')->text());
        self::assertStringContainsString('En attente de paiement', $crawler->filter('body')->text());
        $formate = self::getContainer()->get(\App\Service\PriceFormatter::class)->format(3 * 1999);
        self::assertStringContainsString($formate, $crawler->filter('.cart-total')->text(), 'Le total doit valoir 3 x 19,99 EUR.');

        $em = self::getContainer()->get('doctrine')->getManager();
        $order = $em->getRepository(Order::class)->findOneBy([]);
        self::assertSame($user->getId()->toRfc4122(), $order->getCustomer()->getId()->toRfc4122());
        self::assertSame(OrderStatus::PendingPayment, $order->getStatus());

        $this->client->request('GET', '/fr/panier');
        self::assertSelectorTextContains('.cart', 'Votre panier est vide', 'Le panier doit être vidé.');
    }

    public function testChampsObligatoiresManquantsDonnent422SansCommande(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());

        $this->soumettre(['shipping' => ['street' => '', 'city' => '']]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->nombreDeCommandes());
        self::assertStringContainsString('La rue est obligatoire.', $this->client->getResponse()->getContent());
    }

    public function testTotalSuperieurA20MillionsAfficheUneErreurPropreEtConserveLePanier(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit(['priceInCents' => 500_000_000, 'stock' => 10]), 5);

        $this->soumettre();

        self::assertResponseRedirects('/fr/panier', null, 'Pas d\'erreur 500 : retour au panier.');
        self::assertSame(0, $this->nombreDeCommandes());
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ne peut pas dépasser 20 000 000', str_replace(["\u{00A0}", "\u{202F}"], ' ', $crawler->filter('.flash-error')->text()));
        self::assertSelectorNotExists('.cart-empty', 'Le panier est conservé.');
        self::assertStringNotContainsString('Votre panier est vide', $crawler->filter('.cart')->text());
    }

    public function testPaysDeLivraisonHorsListeRefuse(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());

        $this->soumettre(['shipping' => ['countryCode' => 'US']]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Nous ne livrons pas dans ce pays.', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->nombreDeCommandes());
    }

    public function testFacturationDifferenteEstEnregistree(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());

        $this->soumettre([
            'billingSameAsShipping' => null,
            'billing' => $this->adresse(['city' => 'New York', 'countryCode' => 'US', 'postalCode' => '10001']),
        ]);

        self::assertResponseRedirects();
        $order = self::getContainer()->get('doctrine')->getManager()->getRepository(Order::class)->findOneBy([]);
        self::assertSame('New York', $order->getBillingAddress()->city);
        self::assertSame('US', $order->getBillingAddress()->countryCode, 'La facturation accepte les pays hors livraison.');
        self::assertSame('Paris', $order->getShippingAddress()->city);
    }

    public function testFacturationDifferenteIncompleteRefusee(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());

        $this->soumettre(['billingSameAsShipping' => null, 'billing' => $this->adresse(['street' => ''])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->nombreDeCommandes());
    }

    public function testJetonCsrfInvalideRefuse(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());

        $this->soumettre(['_token' => 'jeton-falsifie']);

        self::assertResponseStatusCodeSame(422, 'Un jeton CSRF invalide doit invalider le formulaire.');
        self::assertSame(0, $this->nombreDeCommandes(), 'Aucune commande ne doit être créée.');
    }

    public function testDoubleSoumissionNeCreeQuUneCommande(): void
    {
        $this->connecte();
        $this->ajouterAuPanier($this->produit());
        $empreinte = $this->empreinte();

        $this->soumettre([], $empreinte);
        self::assertResponseRedirects();
        $premiere = $this->client->getResponse()->headers->get('Location');

        $this->soumettre([], $empreinte);

        self::assertResponseRedirects($premiere, null, 'La double soumission doit renvoyer vers la commande existante.');
        self::assertSame(1, $this->nombreDeCommandes());
    }

    public function testPanierModifieEntreAffichageEtValidationRedirigeAvecAvertissement(): void
    {
        $p = $this->produit();
        $this->connecte();
        $this->ajouterAuPanier($p, 1);
        $empreinte = $this->empreinte();
        $this->ajouterAuPanier($p, 1);

        $this->soumettre([], $empreinte);

        self::assertResponseRedirects('/fr/commande');
        self::assertSame(0, $this->nombreDeCommandes());
        $this->client->followRedirect();
        self::assertSelectorExists('.flash-warning', 'Un avertissement doit expliquer la modification du panier.');
    }

    public function testRecapitulatifDUnAutreClientRenvoie404(): void
    {
        $order = OrderFactory::createOne();
        $this->connecte();

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122());

        self::assertResponseStatusCodeSame(404);
    }

    public function testRecapitulatifVisibleParSonProprietaire(): void
    {
        $user = $this->connecte();
        $order = OrderFactory::createOne(['customer' => $user]);

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
    }

    public function testAdministrateurPeutVoirUneCommande(): void
    {
        $order = OrderFactory::createOne();
        $this->connecte(UserFactory::new()->admin()->create());

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
    }

    public function testRecapitulatifAnonymeRedirigeVersLaConnexion(): void
    {
        $order = OrderFactory::createOne();

        $this->client->request('GET', '/fr/commande/'.$order->getId()->toRfc4122());

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testUuidMalFormeRenvoie404(): void
    {
        $this->connecte();

        $this->client->request('GET', '/fr/commande/pas-un-uuid');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/fr/commande/00000000-0000-4000-8000-000000000000');
        self::assertResponseStatusCodeSame(404, 'Un UUID bien formé mais inconnu ou non v7 doit renvoyer 404.');
    }

    public function testLeLienCommanderEstPresentDansLePanier(): void
    {
        $this->ajouterAuPanier($this->produit());

        $crawler = $this->client->request('GET', '/fr/panier');

        self::assertSelectorExists('a[href="/fr/commande"]');
        self::assertSame('Commander', trim($crawler->filter('a[href="/fr/commande"]')->text()));
    }

    public function testMesCommandesNeListeQueCellesDuClient(): void
    {
        $user = $this->connecte(UserFactory::createOne());
        OrderFactory::createOne(['customer' => $user]);
        OrderFactory::new()->paid()->create(['customer' => $user]);
        $autre = OrderFactory::createOne();

        $crawler = $this->client->request('GET', '/fr/compte');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.cart-table tbody tr'), 'Seules les 2 commandes du client doivent apparaître.');
        self::assertSelectorNotExists('a[href="/fr/commande/'.$autre->getId()->toRfc4122().'"]');
        self::assertStringContainsString('Payée', $crawler->filter('.cart-table')->text());
    }

    public function testMesCommandesVideAfficheUnMessage(): void
    {
        $this->connecte();

        $this->client->request('GET', '/fr/compte');

        self::assertSelectorTextContains('body', 'Vous n\'avez pas encore passé de commande.');
    }
}
