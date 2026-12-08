<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use Symfony\Component\DomCrawler\Crawler;

/** Transitions de commande du back-office (`OrderTransitionController`) : POST + CSRF + workflow. */
final class OrderTransitionTest extends AbstractAdminTestCase
{
    private function statut(Order $order): string
    {
        return (string) $this->sql('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    private function stock(Product $produit): int
    {
        return (int) $this->sql('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function detail(Order $order): Crawler
    {
        return $this->client->request('GET', '/admin/order/'.$this->uuid($order));
    }

    private function jeton(Crawler $page, string $transition): string
    {
        $champ = $page->filter(sprintf('form[action$="/transition/%s"] input[name="_token"]', $transition));
        self::assertCount(1, $champ, 'Le bouton « '.$transition.' » doit être affiché.');

        return (string) $champ->attr('value');
    }

    private function urlTransition(Order $order, string $transition): string
    {
        return '/admin/commandes/'.$this->uuid($order).'/transition/'.$transition;
    }

    public function testExpedierUneCommandePayee(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        $this->detail($order);
        $this->client->submitForm('Expédier');

        self::assertResponseRedirects('/admin/order/'.$this->uuid($order), null, 'Retour sur le détail de la commande.');
        self::assertSame('shipped', $this->statut($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'La commande a été marquée comme expédiée.');
        self::assertSelectorTextContains('body', 'Expédiée');
    }

    public function testRembourserUneCommandePayeeNeRemetPasLeStockEnVente(): void
    {
        $produit = ProductFactory::createOne(['stock' => 7]);
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid, 'lines' => [[$produit, 3]]]);
        // La fabrique applique `pay` : le subscriber a déjà décrémenté le stock (7 - 3).
        self::assertSame(4, $this->stock($produit), 'Pré-condition : stock décrémenté par le paiement.');

        $this->detail($order);
        $this->client->submitForm('Rembourser (sans remise en stock)');

        self::assertSame('refunded', $this->statut($order));
        self::assertSame(4, $this->stock($produit), 'Le remboursement ne doit pas modifier le stock.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'La commande a été remboursée');
    }

    public function testRembourserUneCommandeExpedieeNeRemetPasLeStockEnVente(): void
    {
        $produit = ProductFactory::createOne(['stock' => 4]);
        $order = OrderFactory::createOne(['status' => OrderStatus::Shipped, 'lines' => [[$produit, 1]]]);
        self::assertSame(3, $this->stock($produit), 'Pré-condition : stock décrémenté par le paiement.');

        $this->detail($order);
        $this->client->submitForm('Rembourser (sans remise en stock)');

        self::assertSame('refunded', $this->statut($order));
        self::assertSame(3, $this->stock($produit), 'Le stock doit rester inchangé.');
    }

    public function testAnnulerUneCommandeEnAttenteDePaiement(): void
    {
        $produit = ProductFactory::createOne(['stock' => 6]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 2]]]);

        $this->detail($order);
        $this->client->submitForm('Annuler');

        self::assertSame('cancelled', $this->statut($order));
        self::assertSame(6, $this->stock($produit), 'L\'annulation d\'une commande non payée ne touche pas au stock.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'La commande a été annulée.');
    }

    public function testTransitionImpossibleAffichePuisNeChangeRien(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $page = $this->detail($order);
        $jetonShip = $this->jeton($page, 'ship');
        $jetonRefund = $this->jeton($page, 'refund');
        // La commande est remboursée par ailleurs : les boutons de la page ouverte sont périmés.
        $this->client->request('POST', $this->urlTransition($order, 'refund'), ['_token' => $jetonRefund]);
        self::assertSame('refunded', $this->statut($order));

        $this->client->request('POST', $this->urlTransition($order, 'ship'), ['_token' => $jetonShip]);

        self::assertResponseRedirects('/admin/order/'.$this->uuid($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Transition impossible : la commande est actuellement « Remboursée ».');
        self::assertSame('refunded', $this->statut($order), 'Le statut ne doit pas changer.');
    }

    public function testRejeuDUneTransitionDejaAppliqueeEstRefuse(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $jeton = $this->jeton($this->detail($order), 'refund');
        $this->client->request('POST', $this->urlTransition($order, 'refund'), ['_token' => $jeton]);

        $this->client->request('POST', $this->urlTransition($order, 'refund'), ['_token' => $jeton]);

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Transition impossible');
        self::assertSame('refunded', $this->statut($order));
    }

    public function testAnnulationImpossibleSurCommandePayee(): void
    {
        $order = OrderFactory::createOne();
        $jeton = $this->jeton($this->detail($order), 'cancel');
        // La commande est payée entre-temps (autre onglet, autre administrateur ou client).
        $this->em()->getConnection()->executeStatement("UPDATE orders SET status = 'paid' WHERE id = ?", [$order->getId()->toBinary()]);

        $this->client->request('POST', $this->urlTransition($order, 'cancel'), ['_token' => $jeton]);

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Transition impossible : la commande est actuellement « Payée ».');
        self::assertSame('paid', $this->statut($order), 'Une commande payée ne peut pas être annulée.');
    }

    public function testJetonInvalideNeDeclencheAucuneTransition(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        $this->client->request('POST', $this->urlTransition($order, 'ship'), ['_token' => 'falsifie']);

        self::assertResponseRedirects('/admin/order/'.$this->uuid($order));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Jeton de sécurité invalide');
        self::assertSame('paid', $this->statut($order));
    }

    public function testJetonAbsentNeDeclencheAucuneTransition(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        $this->client->request('POST', $this->urlTransition($order, 'ship'));

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Jeton de sécurité invalide');
        self::assertSame('paid', $this->statut($order));
    }

    public function testLeJetonDUneTransitionNeValidePasUneAutre(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $jetonShip = $this->jeton($this->detail($order), 'ship');

        $this->client->request('POST', $this->urlTransition($order, 'refund'), ['_token' => $jetonShip]);

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Jeton de sécurité invalide');
        self::assertSame('paid', $this->statut($order), 'Le jeton « ship » ne doit pas autoriser « refund ».');
    }

    public function testLeJetonDUneCommandeNeValidePasUneAutreCommande(): void
    {
        $a = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $b = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $jetonA = $this->jeton($this->detail($a), 'ship');

        $this->client->request('POST', $this->urlTransition($b, 'ship'), ['_token' => $jetonA]);

        self::assertSame('paid', $this->statut($b), 'Le jeton de la commande A ne doit pas valider la commande B.');
        self::assertSame('paid', $this->statut($a));
    }

    public function testRequeteGetEstRefuseeEn405(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        $this->client->request('GET', $this->urlTransition($order, 'ship'));

        self::assertResponseStatusCodeSame(405);
        self::assertSame('paid', $this->statut($order));
    }

    /** @return array<string, array{string}> */
    public static function transitionsInterdites(): array
    {
        return [
            'pay' => ['pay'],
            'checkout' => ['checkout'],
            'inconnue' => ['inventee'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitionsInterdites')]
    public function testTransitionsNonExposeesRenvoient404(string $transition): void
    {
        $order = OrderFactory::createOne();

        $this->client->request('POST', $this->urlTransition($order, $transition), ['_token' => 'x']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('pending_payment', $this->statut($order), 'La transition « '.$transition.' » ne doit rien changer.');
    }

    public function testCommandeInconnueRenvoie404(): void
    {
        $this->client->request('POST', '/admin/commandes/01a2554d-323e-71fb-9393-000000000000/transition/ship', ['_token' => 'x']);

        self::assertResponseStatusCodeSame(404);
    }
}
