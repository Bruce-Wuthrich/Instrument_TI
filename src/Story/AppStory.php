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
 * Les commandes restent au statut initial `cart` : le workflow `order_process` arrive à l'étape 9
 * et aucun statut n'est forcé.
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

        // Quelques commandes au statut initial `cart`, avec des lignes figées (snapshot).
        $clients = [$client, ...$autres];
        for ($i = 0; $i < 6; ++$i) {
            $produits = ProductStory::getRandomSet('products', random_int(1, 3));
            OrderFactory::createOne([
                'customer' => $clients[$i % count($clients)],
                'lines' => array_map(static fn ($p) => [$p, random_int(1, 2)], $produits),
            ]);
        }
    }
}
