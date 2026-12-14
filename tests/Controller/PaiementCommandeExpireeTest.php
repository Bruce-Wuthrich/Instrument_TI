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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Paiement factice et page de commande face au délai de paiement (ADR 0007), dans les 4 langues. */
final class PaiementCommandeExpireeTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
    }

    /** @return iterable<string, array{string, string}> langue, message flash de délai dépassé */
    public static function langues(): iterable
    {
        yield 'français' => ['fr', 'Le délai de paiement de cette commande est dépassé'];
        yield 'anglais' => ['en', 'The payment deadline for this order has passed'];
        yield 'espagnol' => ['es', 'El plazo de pago de este pedido ha vencido'];
        yield 'néerlandais' => ['nl', 'De betalingstermijn van deze bestelling is verstreken'];
    }

    /** @return iterable<string, array{string, string, string}> langue, mention « délai dépassé » de la page, « à payer avant » */
    public static function languesPageDeCommande(): iterable
    {
        yield 'français' => ['fr', 'Délai de paiement dépassé', 'À payer avant le'];
        yield 'anglais' => ['en', 'Payment deadline exceeded', 'To be paid before'];
        yield 'espagnol' => ['es', 'Plazo de pago superado', 'Pagar antes del'];
        yield 'néerlandais' => ['nl', 'Betalingstermijn overschreden', 'Te betalen vóór'];
    }

    /** @return array{Order, Product, User} */
    private function commande(string $locale, string $creeeIlYa, OrderStatus $statut = OrderStatus::PendingPayment): array
    {
        $user = UserFactory::createOne();
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::createOne(['customer' => $user, 'locale' => $locale, 'status' => $statut, 'createdAt' => new \DateTimeImmutable('-'.$creeeIlYa), 'lines' => [[$produit, 2]]]);
        $this->client->loginUser($user);

        return [$order, $produit, $user];
    }

    private function url(string $route, Order $order, string $locale, array $params = []): string
    {
        return self::getContainer()->get('router')->generate($route, ['id' => $order->getId()->toRfc4122(), '_locale' => $locale] + $params);
    }

    private function etat(Order $order, Product $produit): array
    {
        $c = self::getContainer()->get('doctrine')->getConnection();

        return [
            'status' => $c->fetchOne('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]),
            'stock' => (int) $c->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]),
        ];
    }

    /** Antidate la commande en base : simule le temps qui passe entre l'affichage de la passerelle et l'envoi du formulaire. */
    private function antidater(Order $order, string $ilYa): void
    {
        self::getContainer()->get('doctrine')->getConnection()->executeStatement(
            'UPDATE orders SET created_at = ? WHERE id = ?',
            [(new \DateTimeImmutable('-'.$ilYa))->format('Y-m-d H:i:s'), $order->getId()->toBinary()],
        );
    }

    #[DataProvider('langues')]
    public function testLaPasserelleRedirigeVersLaCommandeAvecLeMessageSurUneCommandeExpiree(string $locale, string $flash): void
    {
        [$order, $produit] = $this->commande($locale, '25 hours');

        $this->client->request('GET', $this->url('app_fake_payment', $order, $locale));

        self::assertResponseRedirects($this->url('app_order_show', $order, $locale));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', $flash);
        self::assertSame(['status' => 'pending_payment', 'stock' => 10], $this->etat($order, $produit));
    }

    #[DataProvider('langues')]
    public function testLePostSuccesSurCommandeExpireeEstRefuseSansRienModifier(string $locale, string $flash): void
    {
        // Commande encore valide à l'affichage de la passerelle : on récupère le vrai jeton CSRF, puis le délai passe.
        [$order, $produit] = $this->commande($locale, '23 hours');
        $crawler = $this->client->request('GET', $this->url('app_fake_payment', $order, $locale));
        self::assertResponseIsSuccessful();
        $jeton = $crawler->filter('form[action$="/succes"] input[name="_token"]')->attr('value');
        $this->antidater($order, '25 hours');

        $this->client->request('POST', $this->url('app_fake_payment_issue', $order, $locale, ['issue' => 'succes']), ['_token' => $jeton]);

        self::assertResponseRedirects($this->url('app_order_show', $order, $locale));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', $flash);
        self::assertSame(['status' => 'pending_payment', 'stock' => 10], $this->etat($order, $produit), 'Pas de paiement, pas de décrément de stock.');
    }

    public function testLAbandonEstRefuseSurUneCommandeExpiree(): void
    {
        [$order, $produit] = $this->commande('fr', '23 hours');
        $crawler = $this->client->request('GET', $this->url('app_fake_payment', $order, 'fr'));
        $jeton = $crawler->filter('form[action$="/abandon"] input[name="_token"]')->attr('value');
        $this->antidater($order, '25 hours');

        $this->client->request('POST', $this->url('app_fake_payment_issue', $order, 'fr', ['issue' => 'abandon']), ['_token' => $jeton]);

        self::assertResponseRedirects($this->url('app_order_show', $order, 'fr'));
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Le délai de paiement de cette commande est dépassé');
        self::assertSame('pending_payment', $this->etat($order, $produit)['status'], 'L\'annulation est réservée à la tâche planifiée : l\'abandon est refusé.');
    }

    public function testUneCommandeJusteAvantLEcheanceResteUtilisable(): void
    {
        [$order] = $this->commande('fr', '23 hours 59 minutes');

        $this->client->request('GET', $this->url('app_fake_payment', $order, 'fr'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Banque Factice');
    }

    #[DataProvider('languesPageDeCommande')]
    public function testPageDeCommandeEnAttenteNonExpireeAfficheLEcheanceEtLeBoutonPayer(string $locale, string $mentionExpiree, string $avantLe): void
    {
        [$order] = $this->commande($locale, '2 hours');
        $echeance = $order->getCreatedAt()->add(new \DateInterval('PT24H'))->format('d/m/Y H:i');

        $this->client->request('GET', $this->url('app_order_show', $order, $locale));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('p.muted', $avantLe);
        self::assertSelectorTextContains('p.muted', $echeance);
        self::assertSelectorExists('form[action*="'.$order->getId()->toRfc4122().'"] button.button', 'Le bouton Payer doit être proposé.');
        self::assertSelectorTextNotContains('body', $mentionExpiree);
    }

    #[DataProvider('languesPageDeCommande')]
    public function testPageDeCommandeExpireeAfficheLaMentionSansBoutonPayer(string $locale, string $mentionExpiree, string $avantLe): void
    {
        [$order] = $this->commande($locale, '25 hours');

        $this->client->request('GET', $this->url('app_order_show', $order, $locale));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-error', $mentionExpiree);
        self::assertSelectorNotExists('form[action$="/paiement"]', 'Aucun bouton Payer ne doit apparaître sur une commande expirée.');
        self::assertSelectorTextContains('p.muted', $avantLe, 'L\'échéance reste affichée.');
    }

    /** @return iterable<string, array{OrderStatus}> */
    public static function statutsNonEnAttente(): iterable
    {
        yield 'payée' => [OrderStatus::Paid];
        yield 'expédiée' => [OrderStatus::Shipped];
        yield 'annulée' => [OrderStatus::Cancelled];
    }

    #[DataProvider('statutsNonEnAttente')]
    public function testUneCommandeNonEnAttenteNAfficheNiEcheanceNiMentionNiBouton(OrderStatus $statut): void
    {
        [$order] = $this->commande('fr', '48 hours', $statut);

        $this->client->request('GET', $this->url('app_order_show', $order, 'fr'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'À payer avant le');
        self::assertSelectorTextNotContains('body', 'Délai de paiement dépassé');
        self::assertSelectorNotExists('form[action$="/paiement"]');
    }
}
