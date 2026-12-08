# Vue d'ensemble de l'architecture

> Document de référence (étape 12 de `PLAN.md`). Il décrit le code tel qu'il existe ; les choix détaillés sont dans les ADR, le schéma de données dans [`database-schema.md`](database-schema.md), l'environnement Docker dans [`../devops/docker-setup.md`](../devops/docker-setup.md).

## 1. Objet

Plateforme e-commerce **factice** (démonstrateur) de vente de violons et violoncelles (instruments, archets, cordes, étuis, accessoires, entretien) destinée aux passionnés et aux collectionneurs. Les processus externes (paiement, expédition, e-mails) sont simulés.

## 2. Stack

| Brique | Version / précision | Rôle |
|--------|---------------------|------|
| Symfony | 7.4 LTS (`--webapp`) | Framework, routing, sécurité, formulaires, workflow, mailer |
| PHP | 8.5 (image `php:8.5-fpm`) | `declare(strict_types=1)` dans tous les fichiers |
| Doctrine ORM | 3.x (DBAL 4.6) | Persistance, migrations (`doctrine/doctrine-migrations-bundle`) |
| MariaDB | 11.4 | Base relationnelle (mode SQL strict) |
| Twig + AssetMapper | pas de Node.js ni Webpack | Gabarits et assets (`importmap.php`) |
| Symfony UX | `ux-twig-component`, `ux-live-component`, `ux-turbo` | Panier réactif sans JavaScript écrit à la main |
| VichUploaderBundle | 3.x | Téléversement des images produit (`product_image`) |
| LiipImagineBundle | driver `gd` | Miniatures (`product_thumb`, `product_large`) |
| EasyAdminBundle | 5 | Back-office `/admin` |
| symfony/workflow | `state_machine` | Cycle de vie de la commande (`order_process`) |
| Foundry + DoctrineFixturesBundle | `--dev` | Factories et story de démonstration |
| Mailpit | conteneur `mailer` | Capture des e-mails en dev |

Configuration : `config/packages/*.yaml` (notamment `workflow.yaml`, `security.yaml`, `vich_uploader.yaml`, `rate_limiter.yaml`, `liip_imagine.yaml`) et `config/services.yaml` (paramètres `app.*`).

## 3. Découpage de `src/`

| Dossier | Contenu | Règle |
|---------|---------|-------|
| `Controller/` | Contrôleurs publics (`HomeController`, `CatalogueController`, `ProductController`, `CartController`, `CheckoutController`, `FakePaymentController`, `AccountController`, `SecurityController`, `RegistrationController`) | Contrôleurs maigres : délèguent aux services |
| `Controller/Admin/` | `DashboardController` et CRUD EasyAdmin (`Product`, `Category`, `Order`, `User`) ; `OrderTransitionController` (POST des transitions) | `#[IsGranted('ROLE_ADMIN')]` sur chaque contrôleur |
| `Twig/Components/` | `CartCounterComponent`, `CartLiveComponent`, `AddToCartButtonComponent` (`#[AsLiveComponent]`) | Pas de `fetch()` manuel (CLAUDE.md §4.2) |
| `Twig/` | Extensions Twig (`NavigationExtension`, `PriceExtension`, `CountryExtension`) | Formatage des prix en centimes → euros |
| `Service/` | `CartService` (session), `Checkout/` (`OrderPlacer`, `CheckoutSession`, exceptions), `Payment/` (`PaymentProcessor`, `OrderConfirmationMailer`), `Admin/OrderTransitionHandler`, `UserRegistration`, `PriceFormatter` | Logique métier |
| `Payment/` | `PaymentGatewayInterface`, `FakePaymentGateway`, `PaymentResult`, `PaymentStatus` | Passerelle isolée des contrôleurs |
| `Workflow/` | `OrderStatusMarkingStore`, `OrderGuardSubscriber` (gardes `checkout`, `pay` ; `touch()` à chaque transition) | Machine à états (ADR 0005) |
| `EventSubscriber/` | `OrderPaidSubscriber` (`workflow.order_process.completed.pay`) | Stock, date de paiement |
| `EventListener/` | `LoginTimingListener`, `LogoutRefusedListener`, `RegistrationRateLimitListener` | Sécurité d'authentification |
| `Security/Voter/` | `OrderVoter` (`ORDER_VIEW`, `ORDER_PAY`) | Propriété de la commande |
| `Entity/` | `User`, `Category`, `Product`, `ProductImage`, `Order`, `OrderItem`, `Embeddable/PostalAddress` | Modèle (voir `database-schema.md`) |
| `Enum/` | `OrderStatus` (BackedEnum des états), `ProductSort` | — |
| `Repository/` | Repositories Doctrine | Requêtes complexes hors contrôleurs |
| `Dto/` | `CartLine`, `CatalogueQuery`, `ProductPage`, `RegistrationData`, `Checkout/CheckoutData`, `Checkout/AddressData` | Entrées validées |
| `Form/` | `CheckoutType`, `PostalAddressType`, `RegistrationFormType`, `Admin/ProductImageType` | Formulaires |
| `Validator/` | `CategoryDepth`, `LeafCategory` (contraintes de catégorie) | — |
| `Factory/`, `Story/`, `DataFixtures/` | Données de démonstration (DEV uniquement) | Voir section 10 |

## 4. Modèle de données (résumé)

- Entités : `User`, `Category` (arbre à 2 niveaux, ADR 0001), `Product` (champs « collection » optionnels), `ProductImage` (plusieurs images par produit, ADR 0003), `Order`, `OrderItem` (snapshot immuable), embeddable `PostalAddress` (adresses copiées dans la commande, ADR 0004).
- Identifiants UUIDv7 ; montants `int` en centimes (aucun `float`) ; images stockées sous forme de nom de fichier (`VARCHAR(255)`).
- Verrou optimiste : `Product.version` (`#[ORM\Version]`, migration `Version20261208104722`).
- Le panier actif n'est **pas** en base : il vit en session.

Détail : [`database-schema.md`](database-schema.md) ; décisions : [ADR 0001 à 0005](decisions/).

## 5. Parcours client

```mermaid
flowchart LR
    A[Catalogue<br/>/catalogue, /catalogue/slug] --> B[Fiche produit<br/>/produit/uuid]
    B -->|AddToCartButtonComponent| C[Panier Live<br/>/panier, session]
    C -->|connexion exigée| D[Passage en caisse<br/>/commande]
    D -->|OrderPlacer : transaction| E[Commande pending_payment<br/>/commande/uuid]
    E --> F[Paiement factice<br/>/paiement/uuid]
    F -->|Succès : pay| G[Commande paid<br/>stock décrémenté]
    G -->|après commit| H[E-mail de confirmation<br/>Mailpit]
    F -->|Échec : flash, reste payable| F
    F -->|Abandon : cancel| I[Commande cancelled]
```

- Le panier est ouvert aux visiteurs anonymes ; la connexion n'est exigée qu'au moment de commander (décision du 2026-12-03).
- Le compte est obligatoire pour commander (pas de commande invité, Q1).
- `CheckoutController::checkout` compare l'empreinte du panier (`CartService::fingerprint()`) à celle soumise : un panier modifié entre-temps est refusé, et une double soumission renvoie vers la commande déjà créée (`CheckoutSession`).

## 6. Workflow `order_process`

Configuration : `config/packages/workflow.yaml` (`state_machine`, `supports: App\Entity\Order`, `initial_marking: cart`, `audit_trail` activé). Le marking store est `App\Workflow\OrderStatusMarkingStore` : il écrit la propriété privée `Order::$status` ; aucun `setStatus()` public n'existe.

```mermaid
stateDiagram-v2
    [*] --> cart : construction (transitoire, jamais persistée)
    cart --> pending_payment : checkout
    pending_payment --> paid : pay
    pending_payment --> cancelled : cancel
    cart --> cancelled : cancel
    paid --> shipped : ship
    paid --> refunded : refund
    shipped --> refunded : refund
    shipped --> [*]
    cancelled --> [*]
    refunded --> [*]
```

| Transition | De → vers | Garde (`OrderGuardSubscriber`) | Effets |
|------------|-----------|--------------------------------|--------|
| `checkout` | `cart` → `pending_payment` | ≥ 1 ligne ; total > 0 ; total ≤ 20 000 000 € (`MAX_ORDER_TOTAL_IN_CENTS`) | Commande flushée en `pending_payment` par `OrderPlacer` |
| `pay` | `pending_payment` → `paid` | Chaque produit existe, est publié, stock ≥ quantité | `OrderPaidSubscriber` : décrément du stock, `paidAt` ; e-mail après commit |
| `cancel` | `cart`, `pending_payment` → `cancelled` | — | Utilisé par le paiement factice (« Abandon ») et `PaymentProcessor` |
| `ship` | `paid` → `shipped` | — | Back-office uniquement |
| `refund` | `paid`, `shipped` → `refunded` | — | Back-office ; le stock **n'est pas** remis en vente automatiquement |

Points notables :
- Pas de transition `fail` : un paiement refusé laisse la commande en `pending_payment`.
- Pas de réservation de stock au passage en caisse ; le stock est contrôlé par la garde `pay` puis décrémenté sous verrou.
- Tout passage dans une place met à jour `updatedAt` (listener `workflow.order_process.entered`).
- Le contrôle du graphe : `docker compose exec php php bin/console workflow:dump order_process`.

## 7. Paiement factice

- `PaymentGatewayInterface` : `initiate(Order): string` (URL de paiement) et `confirm(Order, string $issue): PaymentResult`. Les contrôleurs ne dépendent que de l'interface, pour basculer plus tard vers une passerelle réelle (Stripe, prévu « plus tard » dans `PLAN.md`).
- `FakePaymentGateway` (alias de l'interface) : trois issues `succes`, `echec`, `abandon` ; la référence de paiement (`FAKE-…`) est générée côté serveur.
- `FakePaymentController` : `GET /paiement/{id}` (page imitant une passerelle) ; `POST /paiement/{id}/{issue}` protégé par un jeton CSRF propre à (commande, issue). `OrderVoter::PAY` exige une commande en `pending_payment` appartenant à l'utilisateur connecté ; sinon, redirection vers la commande avec un message flash (« n'est plus en attente de paiement »). `ORDER_VIEW` refuse en 404 à tout autre que le propriétaire ou un administrateur.
- `PaymentProcessor::process()` :
  - **succès** : transaction ; verrou pessimiste (`PESSIMISTIC_WRITE`) sur la commande puis sur ses produits (ordre d'UUID croissant, contre les interblocages) ; relecture du statut (idempotence) ; `can('pay')` ; `setPaymentReference()` ; `apply('pay')`. En cas d'exception, la file d'e-mails est réinitialisée ;
  - **après commit uniquement** : `OrderConfirmationMailer::sendPending()` envoie l'e-mail de confirmation (visible dans Mailpit) ;
  - **abandon** : transition `cancel` (sous verrou) ;
  - **échec** : aucun changement d'état, message flash.
- Le montant n'est jamais fourni par le client : il est lu dans la commande.

## 8. Back-office (`/admin`)

- `DashboardController` : `#[AdminDashboard(routePath: '/admin')]` et `#[IsGranted('ROLE_ADMIN')]`, plus `access_control ^/admin → ROLE_ADMIN`. La page d'accueil redirige vers la liste des commandes.
- **Produits** (`ProductCrudController`) : CRUD complet, images via `ProductImageType` (Vich). Verrou optimiste : un champ caché `version` (non mappé) est comparé à `Product.version` à la soumission ; un écart refuse l'enregistrement avec un message d'obsolescence.
- **Catégories** : suppression affichée seulement si la catégorie est vide (ni enfants ni produits).
- **Utilisateurs** : création désactivée ; suppression affichée seulement si le compte n'a aucune commande (Q7 ; `RESTRICT` en base).
- **Commandes** (`OrderCrudController`) : lecture seule (création, édition, suppression et suppression par lot désactivées). Les transitions `ship`, `refund`, `cancel` passent par `OrderTransitionController` : POST, jeton CSRF propre à (commande, transition), puis `OrderTransitionHandler`, qui relit la commande sous verrou et applique la transition via le workflow. `pay` et `checkout` ne sont pas accessibles depuis le back-office.

## 9. Sécurité (résumé des mesures en place)

| Domaine | Mesure | Où |
|---------|--------|----|
| Rôles | `ROLE_USER`, `ROLE_ADMIN` (hiérarchie : admin ⊃ user) | `security.yaml` |
| Contrôle d'accès | `access_control` sur `/admin`, `/compte`, `/commande`, `/paiement` ; `#[IsGranted]` sur les contrôleurs admin ; `OrderVoter` | `security.yaml`, contrôleurs |
| Mots de passe | Hachage `auto` ; ≥ 10 caractères, `PasswordStrength` (MEDIUM), `NotCompromisedPassword` | `security.yaml`, `RegistrationData` |
| Énumération | `LoginTimingListener` (temps de réponse égalisé) ; `UniqueEntity` conservé à l'inscription (risque accepté, pas de vérification d'e-mail) | `EventListener/` |
| Anti force brute | `login_throttling` : 5 échecs par minute et par IP + identifiant | `security.yaml` |
| Limitation | Inscription : 5 par heure et par IP (`sliding_window`) | `rate_limiter.yaml`, `RegistrationRateLimitListener` |
| CSRF | Connexion, déconnexion (`LogoutRefusedListener` pour le refus), formulaires Symfony, paiement factice et transitions admin (jetons par action) | contrôleurs, `security.yaml` |
| Identifiants | UUID dans les URL publiques (`Requirement::UUID_V7` sur les commandes et le paiement) | routes |
| Uploads | `Assert\Image` : 2 Mo max, JPEG/PNG/WebP ; nom régénéré (`SmartUniqueNamer`) ; fichiers dans `public/uploads/products/` servis par nginx | `ProductImage`, `vich_uploader.yaml` |
| Intégrité | Montants en `int` ; `OrderItem` immuable ; verrous pessimistes au paiement ; verrou optimiste sur `Product` | entités, `PaymentProcessor` |
| En-têtes HTTP | `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, CSP (appliquée, sans `script-src` strict) et CSP en Report-Only | `docker/nginx/default.conf` |
| Secrets | `APP_SECRET` et identifiants hors dépôt (`.env.local` ignoré par Git) | `.gitignore` |

Points ouverts avant préproduction (voir `.claude/MEMORY.md`) : `trusted_proxies`, `cookie_secure`, CSP avec nonces, HSTS, passerelle factice à restreindre aux environnements de démo, limitation de débit sur `/paiement/*` et `POST /commande`.

## 10. Données de démonstration (DEV uniquement)

- `doctrine:fixtures:load -n` appelle `AppFixtures`, qui vide `public/uploads/products/` puis lance `App\Story\AppStory` (catégories, produits, comptes, commandes).
- Comptes : `admin@instruments.test` (`ROLE_ADMIN`) et `client@instruments.test` (`ROLE_USER`), mot de passe `password`. Ne jamais charger ces données hors développement.
- Les commandes de démo sont en `pending_payment`, `paid`, `shipped` ou `cancelled` (jamais en `cart`).

## 11. Tests

- Framework : PHPUnit (`phpunit.dist.xml`, échec sur deprecation, notice et warning), avec `zenstruck/foundry` (extension PHPUnit ; réinitialisation de la base par les tests qui en ont besoin).
- `tests/bootstrap.php` force `APP_ENV=test` : le conteneur `php` définit `APP_ENV=dev` et Foundry viderait sinon la base de développement.
- Base de test : `app_test` (suffixe `_test` ajouté par `when@test` dans `doctrine.yaml`). Sa création est aujourd'hui manuelle (voir `docker-setup.md`).
- Organisation : `tests/Admin/` (CRUD et transitions EasyAdmin), `tests/Controller/` (tests fonctionnels : panier, catalogue, commande, paiement, sécurité), `tests/Entity/`, `tests/Payment/` (passerelle, `PaymentProcessor`, verrou de version), `tests/Service/` (`CartService`, `OrderPlacer`, prix), `tests/Workflow/` (marking store, parcours du workflow), `tests/Security/` (`OrderVoter`), `tests/Validator/`, `tests/Dto/`, `tests/Story/` (données de démo), `tests/Support/` (`ActionLiveTrait`).
- Commande : `docker compose exec php php bin/phpunit` ; un seul fichier : `docker compose exec php php bin/phpunit tests/Workflow/OrderWorkflowTest.php`.
- Ne jamais lancer deux suites en parallèle : la base `app_test` est partagée.

## 12. Décisions et points ouverts

- Décisions : [ADR 0001 (catégories)](decisions/0001-structure-des-categories.md), [0002 (conventions)](decisions/0002-conventions-du-modele-de-donnees.md), [0003 (images)](decisions/0003-images-multiples-par-produit.md), [0004 (adresses)](decisions/0004-adresses-snapshot-dans-la-commande.md), [0005 (workflow et caisse)](decisions/0005-workflow-order-process-et-passage-en-caisse.md).
- Points ouverts : certificat d'authenticité (booléen retenu, document joint à confirmer) ; annulation automatique des commandes `pending_payment` après 24 h (`app.order_payment_ttl`, commande console non encore écrite) ; intégration Stripe (interface prête, passerelle non implémentée) ; traduction (anglais, espagnol, néerlandais) à venir.
