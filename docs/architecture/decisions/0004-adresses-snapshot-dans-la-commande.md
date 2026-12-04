# ADR 0004 — Adresses de livraison et de facturation copiées dans la commande

- **Statut** : accepté
- **Date** : 2026-12-03
- **Auteur** : agent `architecte`

## Contexte

Le 2026-12-03, l'utilisateur a décidé que la commande conserve **une adresse de livraison et une adresse de facturation**, copiées au moment de l'achat (même principe de snapshot que `OrderItem`). Aucun carnet d'adresses n'a été demandé. Le compte est obligatoire (pas de commande invité).

## Décision

Un **embeddable Doctrine `PostalAddress`**, objet valeur `final` à propriétés `readonly`, intégré deux fois dans `Order` : `shippingAddress` (`columnPrefix: 'shipping_'`) et `billingAddress` (`columnPrefix: 'billing_'`). Ses champs sont : prénom, nom, société (optionnelle), rue, complément (optionnel), code postal (chaîne), ville, code pays ISO 3166-1 alpha-2 et téléphone (optionnel).

Les deux adresses sont passées au constructeur de `Order` et n'ont pas de setter. Elles sont saisies au passage en caisse dans un DTO validé, préremplies avec le prénom et le nom du `User`. La facturation est toujours copiée, même quand elle est identique à la livraison.

## Alternatives écartées

- **Colonnes à plat sur `Order`** : 18 propriétés et autant d'accesseurs dupliqués, sans validation ni logique communes ; l'embeddable produit exactement les mêmes colonnes avec un seul objet.
- **Entité `Address` liée à `User` et référencée par la commande** : une adresse modifiée ou supprimée par le client changerait l'historique, ce qui contredit le snapshot. Elle ne serait acceptable qu'en carnet d'adresses **recopié** dans l'embeddable, une fonctionnalité non demandée et repoussée (évolution compatible).
- **Entité `OrderAddress` séparée** (2 lignes par commande) : jointure supplémentaire et cycle de vie à gérer, sans bénéfice par rapport à l'embeddable.
- **JSON** : pas de validation au niveau du mapping, requêtes et EasyAdmin moins pratiques.

## Conséquences

- La table `orders` gagne 2 × 9 colonnes `shipping_*` / `billing_*`.
- Un embeddable Doctrine ne peut pas être nul dans son ensemble : les deux adresses sont obligatoires pour toute commande, ce qui est cohérent puisqu'une commande n'est créée qu'au passage en caisse.
- Données personnelles : ces adresses sont conservées avec la commande. Comme la suppression d'un compte qui a des commandes est interdite, aucune anonymisation n'est prévue pour l'instant.
- La liste des pays de livraison acceptés reste à confirmer par l'utilisateur. Par défaut, tout code ISO valide est accepté ; une restriction pourra se faire par une liste en configuration.
