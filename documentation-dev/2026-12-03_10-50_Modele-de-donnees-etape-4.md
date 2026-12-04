# Modèle de données (étape 4)

- **Date** : 2026-12-03 10:50
- **Branche** : feature_06_model_de_donner

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Orchestration, recueil des choix de l'utilisateur (questionnaire), rédaction de la fiche, mise à jour du plan et de la mémoire |
| architecte | opus | Première conception (schéma, ADR 0001 proposé, ADR 0002, questions Q1 à Q8) : OK |
| architecte | opus | Intégration des décisions de l'utilisateur (ADR 0001 accepté, ADR 0003 images, ADR 0004 adresses, champs collection) : OK |
| dev-symfony | sonnet | 6 entités, enum, embeddable, 4 repositories, 2 validateurs, provider de sécurité, mapping Vich : OK |
| migrations | sonnet | Migration générée, relue, appliquée ; UUID en `BINARY(16)` retenu : OK |
| verificateur | haiku | Verdict OK |

**Échecs et reprises** : aucun (l'architecte a été relancé une fois, comme prévu, après les réponses de l'utilisateur).

## Fichier(s) modifié(s)

- `docs/architecture/database-schema.md` — créé
- `docs/architecture/decisions/0001-structure-des-categories.md` — créé
- `docs/architecture/decisions/0002-conventions-du-modele-de-donnees.md` — créé
- `docs/architecture/decisions/0003-images-multiples-par-produit.md` — créé
- `docs/architecture/decisions/0004-adresses-snapshot-dans-la-commande.md` — créé
- `src/Enum/OrderStatus.php` — créé
- `src/Entity/Embeddable/PostalAddress.php` — créé
- `src/Entity/User.php` — créé
- `src/Entity/Category.php` — créé
- `src/Entity/Product.php` — créé
- `src/Entity/ProductImage.php` — créé
- `src/Entity/Order.php` — créé
- `src/Entity/OrderItem.php` — créé
- `src/Repository/UserRepository.php` — créé
- `src/Repository/CategoryRepository.php` — créé
- `src/Repository/ProductRepository.php` — créé
- `src/Repository/OrderRepository.php` — créé
- `src/Validator/CategoryDepth.php` — créé
- `src/Validator/CategoryDepthValidator.php` — créé
- `src/Validator/LeafCategory.php` — créé
- `src/Validator/LeafCategoryValidator.php` — créé
- `config/packages/security.yaml` — modifié
- `config/packages/vich_uploader.yaml` — modifié
- `migrations/Version20261203095007.php` — créé
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

### Décisions de l'utilisateur

- Catégories : arbre à 2 niveaux par instrument (Violon, Violoncelle, Entretien et divers), avec 13 sous-catégories.
- Plusieurs images par produit, via l'entité `ProductImage`.
- Adresses de livraison et de facturation copiées dans la commande, via l'embeddable `PostalAddress`.
- Champs « collection » sur `Product` : luthier, année, provenance, certificat, pièce rare.
- Autres réglages par défaut acceptés : compte obligatoire, prix TTC sans frais de port, prénom et nom obligatoires, suppression interdite d'un compte qui a des commandes, pas de vérification d'email, pas d'avis ni de liste de souhaits.

### Entités

- UUIDv7 pour toutes les entités, stocké en `BINARY(16)`. DBAL 4.6 n'a pas de type UUID natif pour MariaDB.
- Montants en `int` (centimes).
- `Order` : pas de `setStatus()`, statut initial `cart`.
- `OrderItem` : `readOnly`, sans setter, créé par `snapshotOf()`, qui copie le nom, le prix et l'image principale du produit.

### Migration

- La migration crée 7 tables, `messenger_messages` comprise.
- Index et unicités nommés.
- Suppressions liées : RESTRICT, CASCADE (`product_image`, `order_item` vers `orders`) et SET NULL (`order_item.product_id`).

## Raison

Étape 4 de `PLAN.md` : poser le modèle de données conforme à CLAUDE.md §4.1, avec les choix de l'utilisateur.

## Vérification

`verificateur` : OK.
- `lint:container`, `lint:twig` et `lint:yaml` passent.
- PHPUnit passe, sans aucun test.
- `composer validate` passe.
- `doctrine:schema:validate` : mapping et base synchronisés.
- `doctrine:migrations:status` : aucune migration en attente.
- `strict_types` présent partout, aucun `float`, aucun `setStatus`, `OrderItem` immuable, identifiants en UUID.

Points à surveiller :
- `ProductImage.imageFilename` est NOT NULL : il faut vérifier à l'exécution que Vich renseigne ce champ avant l'INSERT (étape 5).
- Le dossier `public/uploads/products/.gitignore` reste ignoré par la règle racine `/public/uploads/`. C'est sans conséquence, car Vich crée le dossier.

## Mémoire

`.claude/MEMORY.md` mis à jour :
- « Point de reprise » ;
- « À faire » : CLAUDE.md §4.1 et vérification de Vich ;
- « Décisions » et « Points ouverts » ont été tenus par `architecte` (certificat et pays de livraison restent ouverts).

## Message de commit proposé

```
feat: modèle de données (User, Category, Product, ProductImage, Order, OrderItem) et migration initiale
```
