<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Factory\CategoryFactory;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/** Contrôle d'accès du back-office : anonyme, ROLE_USER, ROLE_ADMIN. */
final class AdminAccessTest extends AbstractAdminTestCase
{
    /** @return array<string, array{string}> */
    public static function pagesDeListe(): array
    {
        return [
            'tableau de bord' => ['/admin'],
            'produits' => ['/admin/product'],
            'catégories' => ['/admin/category'],
            'commandes' => ['/admin/order'],
            'utilisateurs' => ['/admin/user'],
            'nouveau produit' => ['/admin/product/new'],
            'nouvelle catégorie' => ['/admin/category/new'],
        ];
    }

    #[DataProvider('pagesDeListe')]
    public function testAnonymeEstRedirigeVersLaConnexion(string $url): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();

        $client->request('GET', $url);

        self::assertResponseRedirects('/fr/connexion', null, 'Un anonyme doit être renvoyé vers la connexion : '.$url);
    }

    #[DataProvider('pagesDeListe')]
    public function testRoleUserRecoit403(string $url): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => []]));

        $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(403, 'Un simple client ne doit pas accéder à '.$url);
    }

    public function testRoleUserNePeutPasDeclencherUneTransition(): void
    {
        $order = OrderFactory::createOne(['status' => \App\Enum\OrderStatus::Paid]);
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('POST', '/admin/commandes/'.$this->uuid($order).'/transition/ship', ['_token' => 'x']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('paid', $this->sql('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
    }

    public function testAnonymeNePeutPasDeclencherUneTransition(): void
    {
        $order = OrderFactory::createOne(['status' => \App\Enum\OrderStatus::Paid]);
        self::ensureKernelShutdown();
        $client = static::createClient();

        $client->request('POST', '/admin/commandes/'.$this->uuid($order).'/transition/ship', ['_token' => 'x']);

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testAdministrateurAccedeAuTableauDeBordEtAuxListes(): void
    {
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/order', null, 'Le tableau de bord redirige vers la liste des commandes.');

        foreach (['/admin/order', '/admin/product', '/admin/category', '/admin/user', '/admin/product/new', '/admin/category/new'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful('Un administrateur doit accéder à '.$url);
        }
    }

    public function testAdministrateurAccedeAuxPagesDeDetailEtDEdition(): void
    {
        $produit = ProductFactory::createOne();
        $categorie = CategoryFactory::createOne();
        $order = OrderFactory::createOne();
        $client = UserFactory::createOne();

        $urls = [
            '/admin/product/'.$this->uuid($produit),
            '/admin/product/'.$this->uuid($produit).'/edit',
            '/admin/category/'.$this->uuid($categorie),
            '/admin/category/'.$this->uuid($categorie).'/edit',
            '/admin/order/'.$this->uuid($order),
            '/admin/user/'.$this->uuid($client),
            '/admin/user/'.$this->uuid($client).'/edit',
        ];
        foreach ($urls as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful('Un administrateur doit accéder à '.$url);
        }
    }

    public function testCommandesSontEnLectureSeule(): void
    {
        $order = OrderFactory::createOne();
        $id = $this->uuid($order);

        $this->client->request('GET', '/admin/order/new');
        self::assertResponseStatusCodeSame(403, 'La création de commande est interdite.');

        $this->client->request('GET', '/admin/order/'.$id.'/edit');
        self::assertResponseStatusCodeSame(403, 'La modification de commande est interdite.');

        $this->client->request('POST', '/admin/order/'.$id.'/delete', ['token' => 'x']);
        self::assertResponseStatusCodeSame(403, 'La suppression de commande est interdite.');

        $this->client->request('POST', '/admin/order/batch-delete', ['batchActionEntityIds' => [$id], 'ea' => ['batchActionName' => 'delete']]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [400, 403, 404], 'La suppression par lot est interdite.');
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM orders'), 'Aucune commande ne doit avoir été supprimée.');
    }

    public function testCreationDUtilisateurEstInterdite(): void
    {
        $this->client->request('GET', '/admin/user/new');

        self::assertResponseStatusCodeSame(403);
    }
}
