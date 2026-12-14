<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\PostalAddressFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Payment\PaymentProvider;

/** Commandes du back-office : lecture seule, filtres, détail (snapshot, adresses), boutons de transition. */
final class OrderCrudTest extends AbstractAdminTestCase
{
    /** Montant formaté comme dans les gabarits (espaces insécables du formateur). */
    private function prix(int $centimes): string
    {
        return self::getContainer()->get(\App\Service\PriceFormatter::class)->format($centimes);
    }

    /** @return list<string> identifiants (RFC 4122) des commandes listées, dans l'ordre d'affichage */
    private function idsListes(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return array_map(
            static fn (string $href): string => basename(parse_url($href, PHP_URL_PATH)),
            $crawler->filter('table tbody tr')->each(static fn ($tr): string => (string) $tr->filter('a[href*="/admin/order/"]')->first()->attr('href')),
        );
    }

    public function testLaListeAfficheLesCommandesAvecTotalEnEuros(): void
    {
        $produit = ProductFactory::createOne(['priceInCents' => 123_456, 'stock' => 5]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 2]], 'customer' => UserFactory::createOne(['email' => 'lecteur@liste.test'])]);

        $crawler = $this->client->request('GET', '/admin/order');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'lecteur@liste.test');
        self::assertSelectorTextContains('table', $this->prix(246_912));
        self::assertSelectorTextContains('table', 'En attente de paiement');
        // Lecture seule : pas d'action de création, de modification ni de suppression.
        self::assertCount(0, $crawler->filter('a.action-new, a.action-edit, a.action-delete'));
        self::assertSelectorExists('a.action-detail');
    }

    public function testFiltreParStatut(): void
    {
        $payee = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        OrderFactory::createOne(['status' => OrderStatus::Shipped]);
        OrderFactory::createOne();

        $ids = $this->idsListes('/admin/order?filters[status][comparison]=%3D&filters[status][value]=paid');

        self::assertSame([$this->uuid($payee)], $ids, 'Seule la commande payée doit rester.');
    }

    public function testFiltreParStatutExpediee(): void
    {
        OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $expediee = OrderFactory::createOne(['status' => OrderStatus::Shipped]);

        $ids = $this->idsListes('/admin/order?filters[status][comparison]=%3D&filters[status][value]=shipped');

        self::assertSame([$this->uuid($expediee)], $ids);
    }

    public function testFiltreParDateDeCreation(): void
    {
        $ancienne = OrderFactory::createOne();
        $recente = OrderFactory::createOne();
        $this->em()->getConnection()->executeStatement("UPDATE orders SET created_at = '2020-03-01 10:00:00' WHERE id = ?", [$ancienne->getId()->toBinary()]);

        $apres = $this->idsListes('/admin/order?filters[createdAt][comparison]=%3E%3D&filters[createdAt][value]=2025-01-01T00:00');
        $avant = $this->idsListes('/admin/order?filters[createdAt][comparison]=%3C&filters[createdAt][value]=2025-01-01T00:00');

        self::assertSame([$this->uuid($recente)], $apres, 'Seule la commande récente est postérieure à 2025.');
        self::assertSame([$this->uuid($ancienne)], $avant, 'Seule la commande ancienne est antérieure à 2025.');
    }

    public function testDetailAfficheLeSnapshotDesLignes(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Violon Amati', 'priceInCents' => 250_000, 'stock' => 5, 'imagesCount' => 1]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 2]]]);
        $item = $order->getItems()->first();
        $image = $item->getProductImage();
        self::assertNotNull($image, 'Pré-condition : le snapshot contient l\'image principale.');

        // Le produit change ensuite : la commande doit continuer à afficher l'état à l'achat.
        $this->em()->getConnection()->executeStatement("UPDATE product SET name = 'Autre nom', price_in_cents = 1 WHERE id = ?", [$produit->getId()->toBinary()]);

        $crawler = $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Violon Amati');
        self::assertSelectorTextContains('table', $this->prix(250_000), 'Prix unitaire à l\'achat.');
        self::assertSelectorTextContains('table', $this->prix(500_000), 'Sous-total de la ligne.');
        self::assertSelectorTextNotContains('table', 'Autre nom');
        $src = (string) $crawler->filter('table img')->first()->attr('src');
        self::assertStringContainsString($image, $src, 'L\'image du snapshot doit être affichée.');
    }

    public function testDetailAfficheLesAdressesDeLivraisonEtDeFacturation(): void
    {
        $livraison = PostalAddressFactory::new(['street' => '12 rue de la Livraison', 'city' => 'Lyon', 'countryCode' => 'FR']);
        $facturation = PostalAddressFactory::new(['street' => '5 avenue de la Facture', 'city' => 'Bruxelles', 'countryCode' => 'BE']);
        $order = OrderFactory::createOne(['shippingAddress' => $livraison, 'billingAddress' => $facturation]);

        $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '12 rue de la Livraison');
        self::assertSelectorTextContains('body', 'Lyon');
        self::assertSelectorTextContains('body', '5 avenue de la Facture');
        self::assertSelectorTextContains('body', 'Bruxelles');
    }

    public function testDetailAfficheReferenceDePaiementEnLectureSeule(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $order->recordPayment(PaymentProvider::Fake, 'FAKE-0123456789ABCDEF');
        $this->em()->flush();

        $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        self::assertSelectorTextContains('body', 'FAKE-0123456789ABCDEF');
    }

    public function testPaymentReferenceEtPaidAtNeSontPasModifiablesParLeBackOffice(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);
        $order->recordPayment(PaymentProvider::Fake, 'FAKE-ORIGINE');
        $this->em()->flush();
        $id = $this->uuid($order);

        // Aucun formulaire d'édition n'existe (403), et un PATCH direct ne change rien.
        $this->client->request('POST', '/admin/order/'.$id.'/edit', ['Order' => ['paymentReference' => 'PIRATE', 'paidAt' => '2000-01-01T00:00:00']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('PATCH', '/admin/order/'.$id.'/edit', ['ea' => ['newValue' => 'PIRATE', 'propertyName' => 'paymentReference']]);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('FAKE-ORIGINE', $this->sql('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
        self::assertNotSame('2000-01-01 00:00:00', $this->sql('SELECT paid_at FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
    }

    /** @return array<string, array{OrderStatus, list<string>}> */
    public static function boutonsParStatut(): array
    {
        return [
            'en attente de paiement' => [OrderStatus::PendingPayment, ['cancel']],
            'payée' => [OrderStatus::Paid, ['ship', 'refund']],
            'expédiée' => [OrderStatus::Shipped, ['refund']],
            'annulée' => [OrderStatus::Cancelled, []],
            'remboursée' => [OrderStatus::Refunded, []],
        ];
    }

    /** @param list<string> $attendus */
    #[\PHPUnit\Framework\Attributes\DataProvider('boutonsParStatut')]
    public function testSeulsLesBoutonsAutorisesParLeWorkflowSontAffiches(OrderStatus $statut, array $attendus): void
    {
        $order = OrderFactory::createOne(['status' => $statut]);

        $crawler = $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        $affiches = $crawler->filter('form[action*="/transition/"]')->each(static fn ($f): string => basename((string) $f->attr('action')));
        sort($affiches);
        sort($attendus);
        self::assertSame($attendus, $affiches, 'Boutons affichés pour le statut '.$statut->value);
        if ([] === $attendus) {
            self::assertSelectorTextContains('body', 'Aucune action disponible pour ce statut.');
        }
        // Jamais de bouton « payer » ni « passer en caisse » dans le back-office.
        self::assertCount(0, $crawler->filter('form[action*="/transition/pay"], form[action*="/transition/checkout"]'));
    }

    public function testLesFormulairesDeTransitionContiennentUnJetonCsrf(): void
    {
        $order = OrderFactory::createOne(['status' => OrderStatus::Paid]);

        $crawler = $this->client->request('GET', '/admin/order/'.$this->uuid($order));

        foreach ($crawler->filter('form[action*="/transition/"]') as $form) {
            $jetons = (new \Symfony\Component\DomCrawler\Crawler($form))->filter('input[name="_token"]');
            self::assertCount(1, $jetons);
            self::assertNotSame('', $jetons->attr('value'));
            self::assertInstanceOf(\DOMElement::class, $form);
            self::assertSame('post', strtolower($form->getAttribute('method')));
        }
    }

    public function testRechercheParEmailDuClient(): void
    {
        $cible = OrderFactory::createOne(['customer' => UserFactory::createOne(['email' => 'cherche@exemple.test'])]);
        OrderFactory::createOne(['customer' => UserFactory::createOne(['email' => 'autre@exemple.test'])]);

        $ids = $this->idsListes('/admin/order?query=cherche@exemple');

        self::assertSame([$this->uuid($cible)], $ids);
    }
}
