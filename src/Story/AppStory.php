<?php

declare(strict_types=1);

namespace App\Story;

use App\Factory\OrderFactory;
use App\Factory\UserFactory;
use Zenstruck\Foundry\Attribute\AsFixture;
use Zenstruck\Foundry\Story;

/**
 * Jeu de données de démo complet (DEV UNIQUEMENT) : catégories, comptes, catalogue, commandes.
 *
 * Comptes connus (mot de passe « password » pour les deux) :
 * - admin@instruments.test (ROLE_ADMIN) ;
 * - client@instruments.test (ROLE_USER).
 *
 * Les commandes de démo sont en `pending_payment` (jamais en `cart`, ADR 0005) ou dans un état
 * obtenu par les transitions du workflow `order_process` (payée, expédiée, annulée).
 */
#[AsFixture(name: 'main')]
final class AppStory extends Story
{
    public function build(): void
    {
        CategoryStory::load();
        ProductStory::load();

        UserFactory::createOne([
            'email' => 'admin@instruments.test',
            'firstName' => 'Camille',
            'lastName' => 'Administrateur',
            'roles' => ['ROLE_ADMIN'],
        ]);
        $client = UserFactory::createOne([
            'email' => 'client@instruments.test',
            'firstName' => 'Julien',
            'lastName' => 'Client',
        ]);
        $autres = UserFactory::createMany(5);

        // Commandes à lignes figées (snapshot) dans différents états, via le workflow. Les états
        // `paid` et suivants exigent des produits en stock (garde `pay`) : on les tire parmi ceux-ci.
        $clients = [$client, ...$autres];
        $etats = ['pendingPayment', 'pendingPayment', 'paid', 'shipped', 'cancelled', 'pendingPayment'];
        foreach ($etats as $i => $etat) {
            $produits = ProductStory::getRandomSet('products', random_int(1, 3));
            OrderFactory::new()->{$etat}()->create([
                'customer' => $clients[$i % count($clients)],
                'lines' => array_map(static fn ($p) => [$p, random_int(1, min(2, $p->getStock()))], $produits),
            ]);
        }
    }
}
