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
 * Comptes connus (mot de passe `DEMO_PASSWORD`, « password » par défaut en dev / test) :
 * - admin@instruments.test (ROLE_ADMIN) ;
 * - client@instruments.test (ROLE_USER).
 *
 * Les commandes de démo sont en `pending_payment` (jamais en `cart`, ADR 0005) ou dans un état
 * obtenu par les transitions du workflow `order_process` (payée, expédiée, annulée) ; l'une d'elles est déjà expirée (annulée automatiquement par `app:orders:cancel-expired`).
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
        $etats = ['pendingPayment', 'pendingPayment', 'paid', 'shipped', 'cancelled', 'pendingPayment', 'pendingPayment'];
        // La dernière commande est une commande en attente déjà expirée (créée il y a 2 jours), pour démontrer l'annulation automatique (ADR 0007).
        $indexExpiree = \count($etats) - 1;
        // Langue de chaque commande (ADR 0006 § 9) : l'instantané `OrderItem` est pris dans cette langue.
        $locales = ['fr', 'en', 'es', 'nl', 'fr', 'nl', 'es'];
        foreach ($etats as $i => $etat) {
            // Le passage en `paid` décrémente réellement le stock (subscriber) : la disponibilité est
            // donc recalculée à chaque commande. Seuls les produits publiés et en stock sont tirés,
            // sinon la garde `pay` refuserait la transition et `random_int()` recevrait un maximum de 0.
            $disponibles = array_values(array_filter(
                ProductStory::getPool('products'),
                static fn ($p) => $p->isPublished() && $p->getStock() >= 1,
            ));
            if ([] === $disponibles) {
                throw new \LogicException('Aucun produit publié en stock : impossible de générer les commandes de démo.');
            }
            shuffle($disponibles);
            // Produits distincts dans une même commande (tirage sans remise).
            $produits = \array_slice($disponibles, 0, min(random_int(1, 3), \count($disponibles)));
            OrderFactory::new()->{$etat}()->create([
                'customer' => $clients[$i % count($clients)],
                'locale' => $locales[$i],
                'createdAt' => $i === $indexExpiree ? new \DateTimeImmutable('-2 days') : null,
                'lines' => array_map(static fn ($p) => [$p, random_int(1, min(2, $p->getStock()))], $produits),
            ]);
        }
    }
}
