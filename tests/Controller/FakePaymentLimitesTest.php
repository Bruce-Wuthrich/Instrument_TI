<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\Product;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Cas limites de FakePaymentController complétant FakePaymentTest (étape 12). */
final class FakePaymentLimitesTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
    }

    /** @return array{Order, Product} */
    private function commandeDuClient(int $stock = 10, int $quantite = 2): array
    {
        $user = UserFactory::createOne();
        $produit = ProductFactory::createOne(['stock' => $stock, 'isPublished' => true, 'priceInCents' => 1999]);
        $order = OrderFactory::createOne(['customer' => $user, 'lines' => [[$produit, $quantite]]]);
        $this->client->loginUser($user);

        return [$order, $produit];
    }

    private function etat(Order $order, Product $produit): array
    {
        $c = self::getContainer()->get('doctrine')->getConnection();

        return [
            'status' => $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'stock' => (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]),
        ];
    }

    private function id(Order $order): string
    {
        return $order->getId()->toRfc4122();
    }

    public function testIssueInconnueRenvoie404(): void
    {
        [$order] = $this->commandeDuClient();

        $this->client->request('POST', '/fr/paiement/'.$this->id($order).'/hack');

        self::assertResponseStatusCodeSame(404, 'Seules les issues succes, echec et abandon sont routées.');
    }

    public function testLeSuccesEnGetNEstPasAccepte(): void
    {
        [$order, $produit] = $this->commandeDuClient();

        $this->client->request('GET', '/fr/paiement/'.$this->id($order).'/succes');

        self::assertResponseStatusCodeSame(405, 'Un paiement ne doit jamais se déclencher par un simple lien (GET).');
        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
    }

    public function testCommandeInexistanteRenvoie404SurGetEtPost(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $inconnu = (string) new UuidV7();

        $this->client->request('GET', '/fr/paiement/'.$inconnu);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/fr/paiement/'.$inconnu.'/succes');
        self::assertResponseStatusCodeSame(404);
    }

    public function testProduitDepublieEntreTempsBloqueLePaiementEtRenvoieALaPasserelle(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $form = $crawler->selectButton('Simuler succès')->form();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET is_published = 0 WHERE id = ?', [$produit->getId()->toBinary()]);

        $this->client->submit($form);

        self::assertResponseRedirects('/fr/paiement/'.$this->id($order));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'plus disponible');
        self::assertSame(['status' => 'pending_payment', 'stock' => 10], $this->etat($order, $produit));
    }

    public function testProduitSupprimeEntreTempsBloqueLePaiementSansErreur500(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $form = $crawler->selectButton('Simuler succès')->form();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('DELETE FROM product WHERE id = ?', [$produit->getId()->toBinary()]);

        $this->client->submit($form);

        self::assertResponseRedirects('/fr/paiement/'.$this->id($order));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'n\'existe plus');
        self::assertSame('pending_payment', $this->etat($order, $produit)['status']);
    }

    public function testEchecOuAbandonRejouesApresPaiementNeChangentRien(): void
    {
        [$order, $produit] = $this->commandeDuClient(10, 2);
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $succes = $crawler->selectButton('Simuler succès')->form();
        $echec = $crawler->selectButton('Simuler échec (fonds insuffisants)')->form();
        $abandon = $crawler->selectButton('Simuler abandon')->form();
        $this->client->submit($succes);
        self::assertSame(['status' => 'paid', 'stock' => 8], $this->etat($order, $produit));

        foreach ([$echec, $abandon] as $form) {
            $this->client->submit($form);
            self::assertResponseRedirects('/fr/commande/'.$this->id($order));
            $this->client->followRedirect();
            self::assertSelectorTextContains('.flash-info', 'n\'est plus en attente de paiement');
            self::assertSame(['status' => 'paid', 'stock' => 8], $this->etat($order, $produit), 'Une commande payée ne doit pas être annulée par un rejeu.');
        }
    }

    public function testApresUnAbandonLeSuccesRejoueNeDecrementeRienNiNEnvoieDEmail(): void
    {
        [$order, $produit] = $this->commandeDuClient();
        $crawler = $this->client->request('GET', '/fr/paiement/'.$this->id($order));
        $succes = $crawler->selectButton('Simuler succès')->form();
        $this->client->submit($crawler->selectButton('Simuler abandon')->form());

        $this->client->submit($succes);

        self::assertEmailCount(0);
        self::assertSame(['status' => 'cancelled', 'stock' => 10], $this->etat($order, $produit));
    }
}
