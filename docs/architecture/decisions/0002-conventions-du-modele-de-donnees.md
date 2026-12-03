# ADR 0002 — Conventions du modèle de données

- **Statut** : accepté
- **Date** : 2026-12-03
- **Auteur** : agent `architecte`

## Contexte

CLAUDE.md §4.1 impose UUIDv7 pour `Product`, `Order` et `User`, des montants en centimes entiers, `imageFilename` en `VARCHAR(255)` et un `OrderItem` snapshot ; §4.3 interdit de modifier le statut d'une commande hors workflow. Plusieurs points restent à préciser techniquement avant l'étape 4 : identifiant de `Category` et `OrderItem`, nom de la table des commandes, comportement des clés étrangères, mise en œuvre de l'immuabilité.

## Décision

1. **UUIDv7 pour toutes les entités**, y compris `Category`, `ProductImage` et `OrderItem` : une seule convention (Foundry, EasyAdmin, Live components, URL), aucune exception à retenir ; le surcoût (16 octets, colonne `UUID` native MariaDB) est négligeable à cette échelle. L'UUID est affecté dans le constructeur (`new UuidV7()`).
2. **Montants** : `int` en centimes, propriétés suffixées `InCents`, aucun `float` dans le domaine ; `Order.currency` = `CHAR(3)` (`EUR` par défaut) pour préparer Stripe.
3. **`OrderItem`** : `#[ORM\Entity(readOnly: true)]`, valeurs fixées au constructeur, aucun setter ; lien `product` nullable en `ON DELETE SET NULL` (le snapshot fait foi).
4. **Statut** : colonne `orders.status` `VARCHAR(20)` mappée sur `App\Enum\OrderStatus` (`enumType`) ; aucune méthode `setStatus()` publique ; seul le MarkingStore de `order_process` modifie l'état.
5. **Table des commandes** nommée `orders` (`order` est réservé en SQL) ; table utilisateur `` `user` `` comme le génère `make:user`.
6. **Clés étrangères** : `RESTRICT` par défaut (catégories, produits, client d'une commande), `CASCADE` uniquement pour les dépendants stricts (`order_item → orders`, `product_image → product`, ADR 0003), `SET NULL` pour `order_item → product`.
7. **Pas d'extension Gedmo** : dates et slugs gérés explicitement (constructeur, `SluggerInterface`).

## Conséquences

- Les migrations contiennent des colonnes `UUID` natives (MariaDB 11.4) ; à contrôler à la relecture de la première migration.
- Toute modification d'une ligne de commande passe par sa suppression / recréation (en pratique : jamais après la création de la commande).
- Supprimer un utilisateur ayant des commandes est impossible tant qu'une politique d'anonymisation n'est pas décidée.
- Images multiples (ADR 0003) et adresses copiées dans la commande (ADR 0004) complètent ces conventions.
- Le détail complet figure dans `docs/architecture/database-schema.md`.
