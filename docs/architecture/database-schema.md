# Schéma de la base de données

> **Statut : conception validée (étape 4 de `PLAN.md`, 2026-12-03) et implémentée.** Migrations : `Version20261203095007` (schéma initial), `Version20261208104722` (colonne `product.version`, verrou optimiste) et `Version20261210115610` (tables `product_translation` et `category_translation`, colonne `orders.locale`, ADR 0006) et `Version20261213131917` (table `reset_password_request`, ADR 0008) et `Version20261213231559` (paiement Stripe : `orders.payment_provider`, `stripe_checkout_session_id`, `refund_reference` et table `stripe_processed_events`, ADR 0010). Le schéma effectivement créé suit ce document ; en cas d'écart, la migration fait foi.
> Décisions associées : [ADR 0001](decisions/0001-structure-des-categories.md) (catégories), [ADR 0002](decisions/0002-conventions-du-modele-de-donnees.md) (conventions), [ADR 0003](decisions/0003-images-multiples-par-produit.md) (images), [ADR 0004](decisions/0004-adresses-snapshot-dans-la-commande.md) (adresses).

Contexte : boutique factice de **violons et violoncelles** (instruments, dont pièces de collection, archets, cordes, étuis, accessoires) pour passionnés et collectionneurs. Stack : Doctrine ORM 3.8, DBAL 4.6, MariaDB 11.4, Symfony 7.4 LTS, VichUploader 3.0.

## 1. Vue d'ensemble

| Élément | Table | Clé primaire | Rôle |
|---------|-------|--------------|------|
| `App\Entity\User` | `` `user` `` (nom protégé, comme le génère `make:user`) | UUIDv7 | Client ou administrateur |
| `App\Entity\Category` | `category` | UUIDv7 | Arbre de catégories de vente (2 niveaux) |
| `App\Entity\Product` | `product` | UUIDv7 | Article du catalogue, avec champs « collection » optionnels |
| `App\Entity\ProductImage` | `product_image` | UUIDv7 | Image d'un produit (plusieurs par produit, ordonnées) |
| `App\Entity\Order` | `orders` (`order` est un mot réservé SQL) | UUIDv7 | Commande, pilotée par la state machine `order_process` |
| `App\Entity\OrderItem` | `order_item` | UUIDv7 | Ligne de commande, **snapshot immuable** |
| `App\Entity\ProductTranslation` | `product_translation` | UUIDv7 | Nom, description et provenance d'un produit en `en`, `es` ou `nl` (§3.8) |
| `App\Entity\CategoryTranslation` | `category_translation` | UUIDv7 | Nom, slug et description d'une catégorie en `en`, `es` ou `nl` (§3.9) |
| `App\Entity\ResetPasswordRequest` | `reset_password_request` | UUIDv7 | Demande de réinitialisation du mot de passe, sélecteur et empreinte du jeton (§3.10, ADR 0008) |
| `App\Entity\Embeddable\PostalAddress` | — (colonnes préfixées dans `orders`) | — | Adresse copiée dans la commande (livraison et facturation) |
| `App\Enum\OrderStatus` | — (colonne `orders.status`) | — | `BackedEnum` string des états de la commande |

Le **panier actif n'est pas en base** : il vit en session (`CartService`, paires `[productUuid => quantity]`, CLAUDE.md §4.2). Une `Order` n'est créée qu'au passage en caisse (étape 9). **Compte obligatoire** pour commander (pas de commande invité).

### Diagramme

```mermaid
erDiagram
    USER ||--o{ ORDERS : "passe"
    CATEGORY |o--o{ CATEGORY : "parent de"
    CATEGORY ||--o{ PRODUCT : "contient"
    PRODUCT ||--o{ PRODUCT_IMAGE : "illustré par"
    PRODUCT ||--o{ PRODUCT_TRANSLATION : "traduit en (CASCADE)"
    CATEGORY ||--o{ CATEGORY_TRANSLATION : "traduit en (CASCADE)"
    ORDERS ||--|{ ORDER_ITEM : "contient"
    PRODUCT |o--o{ ORDER_ITEM : "référencé par (SET NULL)"
    USER ||--o{ RESET_PASSWORD_REQUEST : "demande (CASCADE)"

    USER {
        uuid id PK
        varchar(180) email UK
        json roles
        varchar(255) password
        varchar(100) first_name
        varchar(100) last_name
        datetime_immutable created_at
    }
    CATEGORY {
        uuid id PK
        uuid parent_id FK "nullable"
        varchar(100) name
        varchar(120) slug UK
        text description "nullable"
        smallint position
    }
    PRODUCT {
        uuid id PK
        uuid category_id FK
        varchar(255) name
        text description
        int price_in_cents
        int stock
        bool is_published
        varchar(150) maker_name "nullable (luthier)"
        smallint year_made "nullable"
        varchar(255) provenance "nullable"
        bool has_certificate
        bool is_rare
        int version "verrou optimiste, défaut 1"
        datetime_immutable created_at
        datetime_immutable updated_at
    }
    PRODUCT_IMAGE {
        uuid id PK
        uuid product_id FK
        varchar(255) image_filename
        varchar(255) alt_text "nullable"
        smallint position
        datetime_immutable updated_at
    }
    ORDERS {
        uuid id PK
        uuid customer_id FK
        varchar(20) status
        int total_in_cents
        char(3) currency
        varchar(5) locale "défaut fr, langue de la commande"
        varchar(255) payment_reference UK "nullable"
        varchar(20) payment_provider "fake ou stripe, nullable"
        varchar(255) stripe_checkout_session_id UK "nullable"
        varchar(255) refund_reference "nullable"
        varchar shipping_xxx "PostalAddress (9 colonnes)"
        varchar billing_xxx "PostalAddress (9 colonnes)"
        datetime_immutable created_at
        datetime_immutable updated_at
        datetime_immutable paid_at "nullable"
    }
    PRODUCT_TRANSLATION {
        uuid id PK
        uuid product_id FK
        varchar(5) locale "en, es, nl"
        varchar(255) name
        text description
        varchar(255) provenance "nullable"
    }
    CATEGORY_TRANSLATION {
        uuid id PK
        uuid category_id FK
        varchar(5) locale "en, es, nl"
        varchar(100) name
        varchar(120) slug
        text description "nullable"
    }
    ORDER_ITEM {
        uuid id PK
        uuid order_id FK
        uuid product_id FK "nullable"
        varchar(255) product_name
        varchar(255) product_image "nullable"
        int unit_price_in_cents
        int quantity
    }
    RESET_PASSWORD_REQUEST {
        binary16 id PK "UUIDv7"
        binary16 user_id FK
        varchar(20) selector "index idx_reset_password_request_selector"
        varchar(100) hashed_token "HMAC, jamais le jeton en clair"
        datetime requested_at
        datetime expires_at
    }
```

## 2. Conventions communes

- **Identifiants** : UUIDv7 pour **toutes** les entités (ADR 0002). Colonne `#[ORM\Column(type: UuidType::NAME, unique: true)]`, propriété typée `Uuid`, valeur affectée dans le constructeur (`new UuidV7()`), donc disponible avant `flush()`. **Stockage réel : `BINARY(16)`** (vérifié sur DBAL 4.6.0, doctrine-bridge 7.4, `serverVersion=11.4.0-MariaDB`) : le type `uuid` de Symfony passe par `getBinaryTypeDeclarationSQL`, et DBAL 4.6 n'a de type natif `UUID` que pour PostgreSQL. Comportement standard de Symfony, conservé ; un type natif MariaDB imposerait un type DBAL personnalisé (non retenu).
- **Montants** : `int` en centimes, suffixe `InCents`. **Aucun `float`**, ni en base, ni en PHP, ni dans les calculs (seul le formatage d'affichage Twig divise par 100). **Prix TTC**, sans détail de TVA ni frais de port (Q3).
- **Dates** : `datetime_immutable` / `\DateTimeImmutable`, affectées dans le constructeur (`createdAt`) et mises à jour explicitement (`updatedAt`) ; pas de dépendance Gedmo.
- **Nommage** : stratégie `underscore` déjà configurée. Contraintes d'unicité et index **nommés explicitement** (`uniq_…`, `idx_…`).
- **Internationalisation (ADR 0006)** : le français reste dans les colonnes de `Category` (`name`, `slug`, `description`) et de `Product` (`name`, `description`, `provenance`), langue de référence et obligatoire. Les traductions en `en`, `es` et `nl` sont dans `product_translation` et `category_translation` (§3.8, §3.9). `ProductImage.altText` reste en français seulement ; `makerName` et `yearMade` ne sont pas traduits. Le snapshot `OrderItem.productName` est figé dans la langue de la commande (`orders.locale`).
- `__toString()` sur `Category`, `Product`, `User` (libellés EasyAdmin, étape 11).

## 3. Entités

### 3.1 `User` (table `` `user` ``)

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `email` | `string(180)` | non | **unique** `uniq_user_email` ; `NotBlank`, `Email`, `Length(max: 180)`, `UniqueEntity('email')` ; pas de vérification d'email (Q8) |
| `roles` | `json` | non | `getRoles()` ajoute toujours `ROLE_USER` ; `ROLE_ADMIN` pour le back-office |
| `password` | `string(255)` | non | **haché** (hasher `auto`) ; le mot de passe en clair n'est jamais mappé |
| `firstName` | `string(100)` | non | **obligatoire** (Q4) : `NotBlank`, `Length(max: 100)` |
| `lastName` | `string(100)` | non | **obligatoire** (Q4) : idem |
| `createdAt` | `datetime_immutable` | non | constructeur |

**Forme de l'e-mail (ADR 0009)** : l'e-mail est stocké normalisé (`App\Security\EmailNormalizer` : `mb_strtolower(trim())`) à l'inscription, à la modification du profil par le client, à la demande de réinitialisation et dans le back-office (`UserCrudController`). Un changement de casse seul n'est pas un changement. La contrainte `UniqueEntity` de l'inscription n'est pas utilisée sur le profil : `App\Validator\EmailAvailable` exclut le compte courant. La modification du profil n'ajoute aucune colonne ni migration.

Relations : `orders` — `OneToMany(targetEntity: Order, mappedBy: 'customer')`, côté inverse, sans cascade.
Implémente `UserInterface`, `PasswordAuthenticatedUserInterface` ; `getUserIdentifier()` = email. Repository avec `PasswordUpgraderInterface`.
Pas de carnet d'adresses : les adresses sont saisies au passage en caisse et copiées dans la commande (ADR 0004).
**Suppression interdite si l'utilisateur a des commandes** (Q7) : FK `RESTRICT` + vérification préalable dans le back-office (action « supprimer » masquée ou refusée avec message).

### 3.2 `Category` (table `category`) — ADR 0001, option A acceptée

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `parent` | `ManyToOne(Category, inversedBy: 'children')` | **oui** | `null` = catégorie racine ; `JoinColumn(onDelete: 'RESTRICT')` |
| `children` | `OneToMany(Category, mappedBy: 'parent')` | — | `OrderBy(['position' => 'ASC'])` |
| `name` | `string(100)` | non | `NotBlank`, `Length(max: 100)` |
| `slug` | `string(120)` | non | **unique** `uniq_category_slug` (slug français ; slugs traduits : §3.9) ; `NotBlank`, `Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')` ; généré via `SluggerInterface` si vide ; URL publique `/{langue}/catalogue/{slug}` (route `app_catalogue_category`) |
| `description` | `text` | oui | — |
| `position` | `smallint` | non | défaut `0` ; ordre du menu ; `PositiveOrZero` |
| `products` | `OneToMany(Product, mappedBy: 'category')` | — | côté inverse |

Règles (validateur `App\Validator\CategoryDepth` ou `Callback`) : profondeur ≤ 2 (si `parent` non nul, `parent.parent` doit être nul) ; une catégorie n'est pas son propre parent ; une catégorie qui a des enfants ne reçoit pas de produits ; suppression interdite si enfants ou produits (FK `RESTRICT`).

Liste initiale (fixtures, étape 5) :

| Racine (slug) | Sous-catégories (slug) |
|---------------|------------------------|
| Violon (`violon`) | Violons (`violons`) · Archets de violon (`archets-violon`) · Cordes de violon (`cordes-violon`) · Étuis de violon (`etuis-violon`) · Accessoires pour violon (`accessoires-violon`) |
| Violoncelle (`violoncelle`) | Violoncelles (`violoncelles`) · Archets de violoncelle (`archets-violoncelle`) · Cordes de violoncelle (`cordes-violoncelle`) · Housses et étuis de violoncelle (`etuis-violoncelle`) · Accessoires pour violoncelle (`accessoires-violoncelle`) |
| Entretien et divers (`entretien-divers`) | Colophanes (`colophanes`) · Entretien et nettoyage (`entretien-nettoyage`) · Accordeurs et métronomes (`accordeurs-metronomes`) |

### 3.3 `Product` (table `product`)

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK ; identifiant de l'URL publique `/{langue}/produit/{id}` |
| `category` | `ManyToOne(Category, inversedBy: 'products')` | non | `JoinColumn(nullable: false, onDelete: 'RESTRICT')` ; `NotNull` ; **catégorie feuille** obligatoire (validateur) |
| `name` | `string(255)` | non | `NotBlank`, `Length(max: 255)` |
| `description` | `text` | non | `NotBlank` |
| `priceInCents` | `integer` | non | `Positive` ; prix TTC en centimes |
| `stock` | `integer` | non | défaut `0` ; `PositiveOrZero` ; modifié uniquement par le subscriber `workflow.order_process.completed.pay` (étape 10) et par l'admin |
| `isPublished` | `boolean` | non | défaut `true` ; retire l'article du catalogue sans le supprimer |
| `images` | `OneToMany(ProductImage, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)` | — | `OrderBy(['position' => 'ASC'])` ; `Count(max: 10)` ; `Valid` |
| `makerName` | `string(150)` | oui | **luthier** ou atelier / marque ; `Length(max: 150)` |
| `yearMade` | `smallint` | oui | **année** de fabrication ; `Range(min: 1500, max: <année courante>)` (contrainte `Callback` ou `LessThanOrEqual` avec expression) |
| `provenance` | `string(255)` | oui | **provenance** en texte libre (ex. « Crémone, Italie », « collection privée, Paris ») ; `Length(max: 255)` |
| `hasCertificate` | `boolean` | non | défaut `false` ; **certificat d'authenticité** fourni avec l'article (voir remarque) |
| `isRare` | `boolean` | non | défaut `false` ; mention « **pièce rare** » (badge, filtre « Collection ») |
| `version` | `integer` | non | défaut `1` ; **verrou optimiste** `#[ORM\Version]` (audit étape 10, M4) : Doctrine l'incrémente à chaque UPDATE du produit ; colonne `version INT DEFAULT 1 NOT NULL` ajoutée par la migration `Version20261208104722` (les lignes existantes prennent `1`) |
| `createdAt` | `datetime_immutable` | non | constructeur |
| `updatedAt` | `datetime_immutable` | non | mis à jour à chaque modification |

Index : `idx_product_published` (`is_published`), `idx_product_rare` (`is_rare`) ; index FK `category_id` automatique.

Verrou optimiste (`version`) : le formulaire d'édition EasyAdmin transmet la version lue dans un champ caché non mappé ; une soumission avec une version différente est refusée (rien n'est enregistré). Le paiement, lui, verrouille la ligne produit en `PESSIMISTIC_WRITE` (ADR 0005, `PaymentProcessor`).
Méthode `getMainImage(): ?ProductImage` = première image de la collection (position la plus basse), ou `null`.
Pas de `slug` produit : l'URL publique utilise l'UUID (CLAUDE.md §4.5).

Champs « collection » : tous optionnels au sens métier (les accessoires les laissent vides / à `false`). Les booléens sont non nullables avec défaut `false` : « non renseigné » et « non » sont équivalents pour l'affichage, ce qui évite une logique à trois états.

> **Certificat : booléen, pas fichier.** Publier le scan d'un certificat d'authenticité sur un site public est peu souhaitable (document de valeur, risque de contrefaçon) et ajouterait un mapping d'upload PDF à sécuriser. Si l'utilisateur veut joindre le document (consultable par l'admin seulement, ou par l'acheteur après paiement), il faudra une entité ou un mapping Vich dédié **hors de `public/`** — **choix à confirmer par l'utilisateur** (voir §7).

> Concurrence sur le stock : la décrémentation (étape 10) devra être atomique (`UPDATE product SET stock = stock - :q WHERE id = :id AND stock >= :q`, ou verrou pessimiste dans la transaction). Stratégie arrêtée à l'étape 9/10.

### 3.4 `ProductImage` (table `product_image`) — ADR 0003

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `product` | `ManyToOne(Product, inversedBy: 'images')` | non | `JoinColumn(nullable: false, onDelete: 'CASCADE')` |
| `imageFilename` | `string(255)` | non* | **nom de fichier seul** (VARCHAR(255), jamais de BLOB, CLAUDE.md §4.1) ; fichier dans `public/uploads/products/` |
| `imageFile` | — (non mappé) | — | `#[Vich\UploadableField(mapping: 'product_image', fileNameProperty: 'imageFilename')]` ; `#[Assert\Image(maxSize: '2M', mimeTypes: ['image/jpeg', 'image/png', 'image/webp'])]` ; `NotNull` à la création |
| `altText` | `string(255)` | oui | texte alternatif (accessibilité), traduisible plus tard |
| `position` | `smallint` | non | défaut `0` ; ordre d'affichage ; **position la plus basse = image principale** |
| `updatedAt` | `datetime_immutable` | non | mis à jour dans `setImageFile()` (exigence Vich pour détecter le changement) |

\* En pratique Vich écrit `imageFilename` au `prePersist` ; si le mapping Doctrine refuse `NULL` avant l'upload, déclarer la colonne `nullable: true` en base et garder `NotNull` sur `imageFile` à la création. `dev-symfony` tranche selon le comportement constaté, en le signalant.

Index : `idx_product_image_position` sur (`product_id`, `position`), **non unique** (une contrainte unique gênerait les réordonnancements).
Entité annotée `#[Vich\Uploadable]` (attributs PHP).

Mapping Vich dans `config/packages/vich_uploader.yaml` :
`product_image` → `uri_prefix: /uploads/products`, `upload_destination: '%kernel.project_dir%/public/uploads/products'`, `namer: Vich\UploaderBundle\Naming\SmartUniqueNamer` (nom régénéré, CLAUDE.md §4.5), `inject_on_load: false`, `delete_on_update: true`, `delete_on_remove: true`.

### 3.5 `Order` (table `orders`)

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK ; utilisé dans les URL (`/{langue}/commande/{id}`, `/{langue}/paiement/{id}`) avec contrôle de propriété |
| `customer` | `ManyToOne(User, inversedBy: 'orders')` | non | `JoinColumn(nullable: false, onDelete: 'RESTRICT')` (Q1 : pas d'invité ; Q7 : suppression interdite) |
| `status` | `string(20)`, `enumType: OrderStatus::class` | non | `OrderStatus::Cart` au constructeur ; index `idx_orders_status` ; **jamais de `setStatus()` public** (§5) |
| `items` | `OneToMany(OrderItem, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)` | — | `Count(min: 1)` |
| `totalInCents` | `integer` | non | `PositiveOrZero` ; = Σ(`unitPriceInCents` × `quantity`), calculé une fois à la création puis figé (TTC, pas de frais de port) |
| `currency` | `string(3)` (fixed) | non | défaut `'EUR'` |
| `locale` | `string(5)` | non | défaut `'fr'` ; langue de la commande (`fr`, `en`, `es`, `nl`) ; fixée au constructeur (`InvalidArgumentException` hors `Locales::SUPPORTED`), **sans setter** ; colonne ajoutée par `Version20261210115610` (les commandes existantes prennent `fr`) |
| `shippingAddress` | `Embedded(PostalAddress, columnPrefix: 'shipping_')` | non | **adresse de livraison copiée** au passage en caisse ; `Valid` |
| `billingAddress` | `Embedded(PostalAddress, columnPrefix: 'billing_')` | non | **adresse de facturation copiée** (identique à la livraison si l'utilisateur coche « même adresse » : la copie est faite quand même) ; `Valid` |
| `paymentReference` | `string(255)` | oui | identifiant de transaction de la passerelle qui a encaissé (fictif `FAKE-…`, ou identifiant de l'intention de paiement `pi_…` avec Stripe) ; **unique** `uniq_orders_payment_reference` |
| `paymentProvider` | `string(20)`, `enumType: PaymentProvider` | oui | passerelle ayant encaissé : `fake` ou `stripe` (`App\Payment\PaymentProvider`) ; nulle tant que la commande n'est pas payée ; colonne `payment_provider` ajoutée par la migration `Version20261213231559` (les commandes déjà payées reçoivent `fake`) ; sert à choisir la passerelle du remboursement |
| `stripeCheckoutSessionId` | `string(255)` | oui | dernière session Stripe Checkout créée pour la commande (`cs_…`) ; **unique** `uniq_orders_stripe_checkout_session_id` (colonne `stripe_checkout_session_id`) ; renseignée au démarrage du paiement, expirée au mieux quand elle est remplacée ou quand le paiement aboutit |
| `refundReference` | `string(255)` | oui | identifiant du remboursement Stripe (remboursement manuel du back-office ou automatique) ; colonne `refund_reference` ; posée par `Order::recordRefund()` juste avant la transition `refund` |
| `createdAt` | `datetime_immutable` | non | constructeur ; **référence de l'échéance de paiement** (ADR 0007) : `createdAt` + `ORDER_PAYMENT_TTL` |
| `updatedAt` | `datetime_immutable` | non | mis à jour à chaque transition (listener `workflow.order_process.entered`, étape 9) |
| `paidAt` | `datetime_immutable` | oui | renseigné par le subscriber de la transition `pay` |

Les deux adresses sont passées au **constructeur** de `Order` et n'ont **pas de setter** : elles font partie du snapshot de la commande.
Pas de numéro de commande séquentiel public ; une référence lisible peut être dérivée de l'UUID à l'affichage.

**Adresse e-mail du client (ADR 0009)** : `Order` ne copie pas l'e-mail du client (ni les adresses `PostalAddress`). Les e-mails de commande (confirmation, annulation, annulation automatique) partent donc vers l'e-mail **courant** du compte, y compris après un changement d'adresse. Un instantané de l'e-mail dans `Order` serait une décision distincte.

**Expiration des commandes en attente (ADR 0007)** : aucune colonne ni index ajouté. L'échéance se calcule sur `createdAt` (instant d'entrée en `pending_payment`, la place `cart` n'est jamais persistée) : une commande `pending_payment` est expirée quand `createdAt + ORDER_PAYMENT_TTL` (défaut `PT24H`) est passé. La requête de la tâche `app:orders:cancel-expired` filtre sur `status = 'pending_payment'` (index `idx_orders_status`) et `createdAt <= :cutoff`, tri `createdAt`, limite 200. Aucune date ni motif d'annulation n'est stocké : la transition `cancel` est tracée par le workflow (journal `audit_trail`).

### 3.6 `PostalAddress` (embeddable, ADR 0004)

`#[ORM\Embeddable]`, classe `final` à propriétés `readonly`, construite en une fois (objet valeur). Colonnes créées deux fois dans `orders` (`shipping_*`, `billing_*`).

| Propriété | Type Doctrine | Null | Contraintes |
|-----------|---------------|------|-------------|
| `firstName` | `string(100)` | non | `NotBlank`, `Length(max: 100)` — prérempli depuis `User` |
| `lastName` | `string(100)` | non | idem |
| `company` | `string(150)` | oui | `Length(max: 150)` |
| `street` | `string(255)` | non | `NotBlank` |
| `streetComplement` | `string(255)` | oui | — |
| `postalCode` | `string(20)` | non | `NotBlank`, `Length(max: 20)` (chaîne : codes étrangers alphanumériques) |
| `city` | `string(100)` | non | `NotBlank` |
| `countryCode` | `string(2)` (fixed) | non | `NotBlank`, `Country` (ISO 3166-1 alpha-2) ; liste de pays autorisés à décider (§7) |
| `phone` | `string(30)` | oui | `Length(max: 30)` ; utile pour le transporteur |

Saisie : DTO `readonly class CheckoutAddressData` validé (`#[MapRequestPayload]` ou formulaire), puis conversion en `PostalAddress` par le service de checkout (étape 9).

### 3.7 `OrderItem` (table `order_item`) — snapshot immuable

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `order` | `ManyToOne(Order, inversedBy: 'items')` | non | `JoinColumn(nullable: false, onDelete: 'CASCADE')` |
| `product` | `ManyToOne(Product)` | **oui** | `JoinColumn(onDelete: 'SET NULL')` ; sert au stock et à « racheter », pas à l'historique |
| `productName` | `string(255)` | non | **copie** du nom dans la langue de la commande (`Product::getLocalizedName($order->getLocale())`) au moment de l'achat |
| `productImage` | `string(255)` | oui | **copie du `imageFilename` de l'image principale** (`Product.getMainImage()`) au moment de l'achat ; `null` si le produit n'a aucune image |
| `unitPriceInCents` | `integer` | non | **copie** de `Product.priceInCents` ; `Positive` |
| `quantity` | `integer` | non | `Positive` |

Immuabilité : `#[ORM\Entity(readOnly: true)]` (aucun UPDATE émis), valeurs fixées par le constructeur ou `OrderItem::snapshotOf(Order $order, Product $product, int $quantity)`, propriétés `private readonly`, **aucun setter**, `getLineTotalInCents(): int` calculé.

> `productImage` : Vich supprime le fichier quand l'image est remplacée ou retirée (`delete_on_*`). L'affichage d'une commande doit tolérer une image absente (image de substitution). L'archivage physique des images est écarté pour l'instant (ADR 0003).

### 3.8 `ProductTranslation` (table `product_translation`) — ADR 0006 § 5

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `product` | `ManyToOne(Product, inversedBy: 'translations')` | non | `JoinColumn(nullable: false, onDelete: 'CASCADE')` ; index `IDX_1846DB704584665A` |
| `locale` | `string(5)` | non | `Choice(Locales::TRANSLATED)` : `en`, `es`, `nl` seulement (le français reste sur `Product`) |
| `name` | `string(255)` | non | `NotBlank`, `Length(max: 255)` |
| `description` | `text` (`LONGTEXT` en MariaDB) | non | `NotBlank` |
| `provenance` | `string(255)` | oui | `Length(max: 255)` ; absente : repli sur la provenance française |

Index unique : `uniq_product_translation_locale` (`product_id`, `locale`), soit une traduction au plus par produit et par langue. Clé étrangère `FK_1846DB704584665A` (`ON DELETE CASCADE`).

- Une traduction est **complète** (nom et description) ou **absente** ; une langue partiellement saisie n'est pas enregistrée (back-office, § 4 de l'ADR).
- Côté `Product` : `translations` en `OneToMany`, `indexBy: 'locale'`, `cascade: persist, remove`, `orphanRemoval: true`, `fetch: EAGER`. Gestion par `addTranslation()`, `removeTranslation(string $locale)` et `getTranslation(string $locale)`.
- Repli : `getLocalizedName(string $locale)`, `getLocalizedDescription()` et `getLocalizedProvenance()` renvoient le français si la traduction manque. Pas de slug produit (URL par UUID).

### 3.9 `CategoryTranslation` (table `category_translation`) — ADR 0006 § 6

| Propriété | Type Doctrine | Null | Contraintes / remarques |
|-----------|---------------|------|-------------------------|
| `id` | `uuid` (v7) | non | PK |
| `category` | `ManyToOne(Category, inversedBy: 'translations')` | non | `JoinColumn(nullable: false, onDelete: 'CASCADE')` ; index `IDX_3F2070412469DE2` |
| `locale` | `string(5)` | non | `Choice(Locales::TRANSLATED)` : `en`, `es`, `nl` seulement |
| `name` | `string(100)` | non | `NotBlank`, `Length(max: 100)` |
| `slug` | `string(120)` | non | `NotBlank`, `Length(max: 120)`, même expression régulière que le slug français (`/^[a-z0-9]+(?:-[a-z0-9]+)*$/`) ; segment de l'URL `/{langue}/catalogue/{slug}` |
| `description` | `text` (`LONGTEXT` en MariaDB) | oui | — |

Index uniques :
- `uniq_category_translation_locale` (`category_id`, `locale`) : une traduction par catégorie et par langue ;
- `uniq_category_translation_slug` (`locale`, `slug`) : un slug par langue.

Clé étrangère `FK_3F2070412469DE2` (`ON DELETE CASCADE`). Les collisions avec un **slug français** ne sont pas couvertes par ces index : elles sont refusées à la validation par la contrainte de classe `App\Validator\UniqueLocalizedSlug` sur `Category` (un slug traduit ne reprend pas le slug français d'une autre catégorie, et inversement). La résolution des slugs (301 vers le slug traduit, repli sur le français, 404) est décrite dans [`overview.md`](overview.md) §9.8.

### 3.10 `ResetPasswordRequest` (table `reset_password_request`) — ADR 0008

Demande de réinitialisation du mot de passe, gérée par `symfonycasts/reset-password-bundle` (classes écrites à la main, sans `make:reset-password`). Le jeton en clair n'est jamais stocké : seuls le **sélecteur** (début du jeton, 20 caractères) et l'**empreinte HMAC** du jeton sont en base.

| Colonne | Type Doctrine | Null | Contraintes / remarques |
|---------|---------------|------|-------------------------|
| `id` | `uuid` (v7), `BINARY(16)` | non | PK, `new UuidV7()` dans le constructeur |
| `user_id` | `ManyToOne(User)` | non | `JoinColumn(nullable: false, onDelete: 'CASCADE')` ; FK `FK_7CE748AA76ED395`, index `IDX_7CE748AA76ED395` |
| `selector` | `VARCHAR(20)` | non | index `idx_reset_password_request_selector` (recherche à chaque validation) ; non unique |
| `hashed_token` | `VARCHAR(100)` | non | empreinte HMAC du jeton (vérificateur comparé avec `hash_equals`) |
| `requested_at` | `DATETIME` | non | renseigné par le trait du bundle |
| `expires_at` | `DATETIME` | non | 1 h après la demande (`symfonycasts_reset_password.lifetime: 3600`) |

- Pas de setter ; constructeur `(User $user, \DateTimeInterface $expiresAt, string $selector, string $hashedToken)`.
- Anti-rafale : 15 min minimum entre deux demandes pour un même compte (`throttle_limit: 900`, contrôlé par le bundle) ; ramasse-miettes des demandes expirées depuis plus d'une semaine (`enable_garbage_collection: true`).
- `PasswordResetter` supprime **toutes** les demandes du compte après une réinitialisation réussie ; `app:user:password`, l'administrateur qui change l'email d'un compte (`UserCrudController`, même transaction) et le client qui change son e-mail ou son mot de passe (`ProfileUpdater`, `PasswordChanger`, ADR 0009) les suppriment aussi.
- **Exception assumée** à la règle `RESTRICT` (ADR 0002) : la demande disparaît avec son compte (`CASCADE`), comme les tables de traduction. Un compte avec commandes ne peut toujours pas être supprimé (§6).
- Aucune relation inverse sur `User` (pas de collection `resetPasswordRequests`).

### 3.11 `StripeProcessedEvent` (table `stripe_processed_events`) — ADR 0010

Trace d'un événement Stripe traité : idempotence du webhook et suivi des remboursements automatiques. Créée par la migration `Version20261213231559` (la même que les colonnes de `orders`, §3.5). Aucune donnée personnelle : ni e-mail, ni adresse, ni corps de l'événement.

| Colonne | Type | Null | Contraintes / remarques |
|---------|------|------|-------------------------|
| `id` | `BINARY(16)` (uuid v7) | non | PK |
| `event_id` | `VARCHAR(255)` | non | identifiant Stripe de l'événement (`evt_…`) ; **unique** `uniq_stripe_processed_events_event_id` : un événement redélivré n'est jamais retraité |
| `event_type` | `VARCHAR(100)` | non | type Stripe (`checkout.session.completed`, `checkout.session.expired`…) |
| `order_id` | `BINARY(16)` (`ManyToOne(Order)`) | oui | FK `FK_FE4A06538D9F6D38` `ON DELETE RESTRICT` ; index `idx_stripe_processed_events_order` ; nul si la commande n'est pas de confiance (`ignored`, `manual_review` sans commande) |
| `checkout_session_id` | `VARCHAR(255)` | oui | session Stripe (`cs_…`) |
| `payment_intent_id` | `VARCHAR(255)` | oui | intention de paiement (`pi_…`) : cible d'un remboursement |
| `outcome` | `VARCHAR(20)`, `enumType: StripeEventOutcome` | non | voir ci-dessous |
| `refund_reason` | `VARCHAR(30)`, `enumType: AutoRefundReason` | oui | motif du remboursement automatique (ou de la revue manuelle) |
| `refund_id` | `VARCHAR(255)` | oui | identifiant du remboursement Stripe, une fois créé |
| `created_at`, `updated_at` | `DATETIME` | non | `updated_at` mis à jour à chaque changement d'issue |

**États (`outcome`)** :

| Valeur | Signification | Final |
|--------|---------------|-------|
| `applied` | paiement appliqué à la commande (stock décrémenté, e-mail de confirmation envoyé après commit) | oui |
| `ignored` | événement sans effet : autre type (dont `checkout.session.expired`), mode production, autre instance, session non créée par l'application, session non payée | oui |
| `refund_pending` | paiement encaissé mais non applicable : remboursement automatique à effectuer | non (repris par le worker et la tâche planifiée) |
| `refunded` | remboursement automatique effectué (`refund_id` renseigné) ; e-mail « paiement remboursé » | oui |
| `refund_failed` | Stripe a refusé le remboursement de façon définitive : traitement manuel dans le tableau de bord | oui |
| `manual_review` | paiement sans commande de confiance (commande inconnue, UUID ou référence de session incohérents) : **jamais** remboursé automatiquement | oui |

Motifs (`refund_reason`, `App\Enum\AutoRefundReason`) : `expired` (commande expirée), `order_cancelled`, `out_of_stock` (stock insuffisant), `already_paid` (commande déjà payée), `amount_mismatch` (montant ou devise différents), `order_not_found`.

- `StripeEventOutcome::isFinal()` : tout état sauf `refund_pending` ; un événement final n'est jamais retraité.
- `refund_pending` est réservé par une mise à jour conditionnelle (`updated_at`) avant reprise (`StripePendingRefundRetrier`, événements plus vieux de 30 min, 50 au plus par passage), ce qui évite un double remboursement ; la clé d'idempotence côté Stripe est `refund-{payment_intent}`.
- Pas de suppression automatique : la table n'est jamais purgée par l'application.

## 4. `OrderStatus`

`enum OrderStatus: string` :

| Cas | Valeur (= place du workflow) | Libellé FR |
|-----|------------------------------|------------|
| `Cart` | `cart` | Panier |
| `PendingPayment` | `pending_payment` | En attente de paiement |
| `Paid` | `paid` | Payée |
| `Shipped` | `shipped` | Expédiée |
| `Cancelled` | `cancelled` | Annulée |
| `Refunded` | `refunded` | Remboursée |

`label(): string` fournit le libellé français (remplacé plus tard par `TranslatableInterface`).

## 5. Workflow `order_process` (ADR 0005)

- `state_machine` `order_process`, `supports: App\Entity\Order`, `places: 'App\Enum\OrderStatus::*'`, `initial_marking: cart` ; `audit_trail` activé ;
- `marking_store: { service: App\Workflow\OrderStatusMarkingStore }` : le marking store `method` de Symfony 7.4 exige un setter ou une propriété **publics**, donc un marking store dédié écrit la propriété privée `status` par réflexion ; **aucun `setStatus()` public** ;
- transitions : `checkout` (cart → pending_payment), `pay` (pending_payment → paid), `cancel` (cart, pending_payment → cancelled), `ship` (paid → shipped), `refund` (paid, shipped → refunded) ; pas de `fail` (l'échec de paiement laisse la commande en `pending_payment`) ;
- la place `cart` est transitoire : la commande est construite en `cart`, passe `checkout` et n'est flushée qu'en `pending_payment` (**aucune ligne `orders` en `cart`**) ;
- gardes : `checkout` (≥ 1 ligne, total > 0) ; `pay` (produit existant, publié, stock ≥ quantité) ; listener `entered` → `Order::touch()` ;
- `workflow.order_process.completed.pay` : décrémentation du stock (sous verrou `PESSIMISTIC_WRITE`), `paidAt`, email de confirmation (étape 10) ;
- aucune réservation de stock au passage en caisse ; aucune migration pour l'étape 9.

## 6. Clés étrangères

| FK | Cible | `ON DELETE` | Justification |
|----|-------|-------------|---------------|
| `category.parent_id` | `category.id` | `RESTRICT` | pas de suppression en cascade d'un sous-arbre |
| `product.category_id` | `category.id` | `RESTRICT` | un produit a toujours une catégorie |
| `product_image.product_id` | `product.id` | `CASCADE` | une image n'existe pas sans son produit (fichiers supprimés par Vich via l'ORM) |
| `orders.customer_id` | `user.id` | `RESTRICT` | suppression d'un compte avec commandes interdite (Q7) |
| `order_item.order_id` | `orders.id` | `CASCADE` | une ligne n'existe pas sans sa commande |
| `order_item.product_id` | `product.id` | `SET NULL` | le snapshot reste valide si le produit est supprimé |
| `product_translation.product_id` | `product.id` | `CASCADE` | une traduction n'existe pas sans son produit |
| `category_translation.category_id` | `category.id` | `CASCADE` | une traduction n'existe pas sans sa catégorie |
| `reset_password_request.user_id` | `user.id` | `CASCADE` | une demande de réinitialisation n'existe pas sans son compte (ADR 0008, §3.10) |
| `stripe_processed_events.order_id` | `orders.id` | `RESTRICT` | un événement Stripe traité garde sa trace : une commande référencée ne peut pas être supprimée sans l'effacer d'abord (ADR 0010, §3.11). L'application ne supprime pas de commande |

## 7. Questions tranchées par l'utilisateur (2026-12-03)

| # | Question | Décision |
|---|----------|----------|
| — | Structure des catégories | Option A (arbre à 2 niveaux par instrument) et liste initiale acceptées (ADR 0001) |
| Q1 | Commande sans compte | **Non** : compte obligatoire |
| Q2 | Adresse de livraison / facturation | **Oui**, copiées dans la commande (embeddable `PostalAddress`, ADR 0004) |
| Q3 | TVA, frais de port | Prix **TTC**, pas de TVA détaillée, **pas de frais de port** |
| Q4 | Prénom / nom | **Obligatoires** |
| Q5 | Champs collection | **Oui**, tous optionnels : luthier, année, provenance, certificat, pièce rare |
| Q6 | Avis, liste de souhaits, images multiples | **Plusieurs images** par produit (ADR 0003) ; **pas** d'avis ni de liste de souhaits |
| Q7 | Suppression d'un compte avec commandes | **Interdite** |
| Q8 | Vérification de l'email | **Non** |

Points restant à confirmer par l'utilisateur (non bloquants pour l'étape 4, hypothèse retenue entre parenthèses) :
- **Certificat** : simple mention oui/non, ou document joint consultable en privé ? (booléen `hasCertificate`)
- **Pays de livraison** acceptés : France seule, Union européenne, ou monde ? (tout pays ISO valide ; restriction possible par une liste en configuration)

## 8. Évolutions anticipées (non implémentées)

- Langue préférée sur `User` (reportée, ADR 0006) : aucune colonne aujourd'hui.
- Slug de produit par langue (hors périmètre de l'ADR 0006) : aucune colonne aujourd'hui.
- Carnet d'adresses lié à `User` (préremplissage du checkout), toujours recopié dans `PostalAddress` (ADR 0004).
- Second axe « famille d'instrument » sur `Product` si une navigation transversale devient nécessaire (ADR 0001).
- Document de certificat privé (hors `public/`) si l'utilisateur le demande.

## 9. Plan d'implémentation

**`dev-symfony`** (fichiers écrits directement, `declare(strict_types=1)`, promotion de propriétés, attributs Doctrine / Validator / Vich) :
1. `src/Enum/OrderStatus.php`.
2. `src/Entity/Embeddable/PostalAddress.php` (couvert par le mapping Doctrine existant `App\Entity`, aucune configuration supplémentaire).
3. `src/Entity/User.php` + `src/Repository/UserRepository.php` (`PasswordUpgraderInterface`) ; provider `entity` (propriété `email`) dans `config/packages/security.yaml`.
4. `src/Entity/Category.php` + `src/Repository/CategoryRepository.php` ; `src/Validator/CategoryDepth.php` + `CategoryDepthValidator.php`.
5. `src/Entity/Product.php` + `src/Repository/ProductRepository.php` ; `src/Validator/LeafCategory.php` + `LeafCategoryValidator.php`.
6. `src/Entity/ProductImage.php` (pas de repository dédié nécessaire) ; mapping `product_image` dans `config/packages/vich_uploader.yaml` ; dossier `public/uploads/products/` avec `.gitignore` (ignorer les fichiers téléversés, garder le dossier ; les images de démo de l'étape 5 seront copiées par les fixtures depuis un dossier versionné, ex. `assets/demo/products/` ou `fixtures/images/`, à arrêter par `testeur`).
7. `src/Entity/Order.php` + `src/Repository/OrderRepository.php`.
8. `src/Entity/OrderItem.php` (`readOnly: true`, `snapshotOf()`).
9. Contrôles : `docker compose exec php php bin/console doctrine:mapping:info`, `docker compose exec php php bin/console doctrine:schema:validate --skip-sync`, `docker compose exec php php bin/console lint:container`, `lint:yaml config/`.

**`migrations`** :
10. `docker compose exec php php bin/console make:migration`.
11. Relire le SQL : colonnes `UUID` natives ; montants en `INT` ; `year_made` `SMALLINT` ; 2 × 9 colonnes `shipping_*` / `billing_*` ; unicités `uniq_user_email`, `uniq_category_slug`, `uniq_orders_payment_reference` ; index `idx_orders_status`, `idx_product_published`, `idx_product_rare`, `idx_product_image_position` ; FK `RESTRICT` / `CASCADE` (`product_image`, `order_item.order_id`) / `SET NULL` (`order_item.product_id`) conformes au §6.
12. `docker compose exec php php bin/console doctrine:migrations:migrate -n` puis `docker compose exec php php bin/console doctrine:schema:validate`.

**`verificateur`** : lints + tests.

**`testeur`** (étape 5 et tests du modèle) :
- `OrderItem` : aucun setter public (réflexion), `snapshotOf()` copie nom, prix et image principale, total de ligne ;
- `Order` : total = Σ lignes, statut initial `cart`, pas de `setStatus`, adresses non modifiables ;
- `PostalAddress` : validation (pays ISO, champs obligatoires) ;
- `Category` : profondeur ≤ 2, pas d'auto-parenté ; `Product` : catégorie feuille, prix > 0, stock ≥ 0, année dans la plage, 10 images au plus ;
- `Product::getMainImage()` : image de position la plus basse, `null` sans image ;
- factories Foundry + story de la liste initiale des 16 catégories.
