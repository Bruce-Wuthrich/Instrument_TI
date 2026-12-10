# ADR 0006 — Internationalisation (fr, en, es, nl) : routage, interface et catalogue

- **Statut** : accepté (réponses de l'utilisateur du 2026-12-09) ; deux points de détail restent à confirmer, voir la fin du document. **Amendé le 2026-12-10** pour décrire le code final : voir « Révision du 2026-12-10 » en fin de document. Les sections précédentes sont conservées telles qu'acceptées ; en cas de divergence, la révision fait foi.
- **Date** : 2026-12-09 (proposé puis révisé et accepté le même jour) ; révision le 2026-12-10
- **Auteur** : agent `architecte`

## Contexte

Décisions de l'utilisateur (2026-12-09), non rediscutées ici :

- quatre langues traitées dans cette étape : **fr** (par défaut et langue de référence), **en**, **es**, **nl** ;
- langue portée par un **préfixe d'URL**, et choisie avec un **sélecteur dans l'en-tête** ;
- **chemins et slugs traduits** (`/en/cart`, `/en/catalogue/violins`, `/es/carrito`…) ;
- `/` redirige (302) selon la langue du navigateur ; les **anciennes URL sans préfixe donnent une 404**, sans redirection ;
- on traduit **l'interface** (gabarits, formulaires, messages flash, messages de validation, email de confirmation, pages d'erreur et de limitation) **et le contenu du catalogue** (textes des produits, noms et slugs des catégories) ;
- le **back-office EasyAdmin reste en français**, sur `/admin` sans préfixe, et propose des **onglets fixes par langue** (Anglais, Espagnol, Néerlandais) sur les fiches Produit et Catégorie ;
- en l'absence de traduction, le contenu s'affiche en français ; le nom d'une ligne de commande est archivé dans la langue du client ; les prix suivent le format de chaque langue (euro partout) ; `altText` reste saisi en français seulement ; « Maison Lutherie » n'est pas traduit ; la langue préférée sur `User` est reportée ; les traductions sont rédigées par Claude et relues par l'utilisateur.

État du code constaté (branche `feature_15_translate`, base `6376d03`) :

- `framework.default_locale: fr`, dossier `translations/` vide, aucun `|trans` dans les gabarits : tout le texte est en français littéral (gabarits, `addFlash`, `TransitionBlocker` de `OrderGuardSubscriber`, avis de `CartService` et des composants Live, `OrderStatus::label()`, `ProductSort::label()`, libellés des formulaires, attributs `Assert`).
- Les routes sont chargées par `controllers: resource: routing.controllers` (tous les contrôleurs, `Admin/` compris). Le tableau de bord EasyAdmin est déclaré par `#[AdminDashboard(routePath: '/admin')]` ; `OrderTransitionController` (Admin) a son propre `#[Route]`. Les composants Live répondent sur `/_components`.
- `security.yaml` : `access_control` par chemin (`^/compte`, `^/commande`, `^/paiement`, `^/admin`) ; `form_login` et `logout` désignent des **noms de route**. `RegistrationRateLimitListener`, `PaymentRateLimitListener` et `FakePaymentSwitchListener` testent l'attribut `_route`.
- `Product` porte `name`, `description`, `provenance` (et `makerName`, nom propre) ; **les produits n'ont pas de slug** (URL par UUIDv7). `Category` porte `name`, `slug` (unique, `/catalogue/{slug}` résolu par `#[MapEntity(mapping: ['slug' => 'slug'])]`), `description`. `ProductImage` porte `altText`. `Product` a un verrou optimiste `#[ORM\Version]`, et `ProductCrudController` vérifie déjà une version attendue (champ caché non mappé ajouté dans `createEditFormBuilder`).
- `OrderItem` (readOnly, ADR 0002) copie `productName` via `OrderItem::snapshotOf()`. L'email de confirmation (`OrderConfirmationMailer`) est un `TemplatedEmail` à contexte scalaire ; il est routé vers Messenger `async` en préproduction, donc **rendu dans le worker**, sans requête HTTP.
- `PriceFormatter` formate les centimes au format français par calcul entier ; `CountryExtension` et `PostalAddressType` utilisent `Countries::getName($code, 'fr')` ; les dates passent par `|date('d/m/Y')`. Aucune page d'erreur personnalisée.
- Ni Gedmo, ni KnpLabs DoctrineBehaviors dans `vendor/`. Versions installées : Doctrine ORM 3.8.0, EasyAdmin 5.10.4, UX Live Component 3.8.1, Symfony 7.4. `ext-intl` est installée dans les images PHP de dev, de prod et dans la CI.

Vérifications faites dans `vendor/` :

- **Chemins localisés** : `AttributeClassLoader` transforme `#[Route(path: ['fr' => …, 'en' => …], name: 'x')]` en routes `x.fr`, `x.en`…, chacune avec `_locale` par défaut, `requirements: _locale = <langue>` et `_canonical_route: x`.
- **Préfixe localisé à l'import** : `PrefixTrait::addPrefix()` accepte un tableau `{fr: /fr, en: /en, …}` ; il applique le bon préfixe à une route déjà localisée, duplique une route non localisée en une route par langue, et lève une exception si une langue de la route n'a pas de préfixe. `trailing_slash_on_root: false` donne `/fr` pour l'accueil.
- **Nom de route à l'exécution** : `UrlMatcher::getAttributes()` (et le matcher compilé) remplace le nom par `_canonical_route`. **`_route` vaut donc `app_cart`, et non `app_cart.en`** ; `_route_params` contient `_locale`. Les écouteurs qui comparent `_route`, `HttpUtils::checkRequestPath()` (form_login, logout) et `path(_route, _route_params)` restent compatibles sans changement.
- **Génération** : `path('app_cart')` choisit `app_cart.<locale>` d'après `_locale` passé en paramètre ou présent dans le contexte du routeur. `LocaleListener` et `LocaleSwitcher::setLocale()` alimentent ce contexte.
- **`access_control`** accepte l'option `route` (expression régulière sur `_route`, évaluée après le routage).
- **Email** : `TemplatedEmail::locale()` est sérialisé avec le message, et `BodyRenderer` rend le gabarit dans `LocaleSwitcher::runWithLocale()`.
- **Divers** : ORM 3.8 charge les `OneToMany` en `EAGER` par lots (`UnitOfWork::eagerLoadCollections`) ; `debug:translation` renvoie le code 65 en cas de clé manquante.

## Décision

### 1. Liste des langues : une seule source

- `config/packages/translation.yaml` : `framework.enabled_locales: [fr, en, es, nl]`, `default_locale: fr`, `translator.fallbacks: [fr]`.
- Classe `App\I18n\Locales` : constantes `DEFAULT = 'fr'`, `SUPPORTED = ['fr', 'en', 'es', 'nl']`, `TRANSLATED = ['en', 'es', 'nl']`, et libellés français du back-office (`'en' => 'Anglais'`…). Paramètre de conteneur `app.locale_requirement: 'fr|en|es|nl'` pour la route Live.
- Un test unitaire vérifie la concordance entre `Locales::SUPPORTED`, `%kernel.enabled_locales%`, `app.locale_requirement` et les clés de préfixe de `config/routes.yaml`.

### 2. Routage : préfixe localisé, chemins localisés

**Mécanisme** : on utilise les routes localisées natives de Symfony. Le paramètre `/{_locale}` générique n'est pas retenu, car il ne permet pas un chemin différent par langue.

- `config/routes.yaml` remplace `routing.controllers` par trois imports :
  - **contrôleurs publics** : `resource: { path: ../src/Controller/, namespace: App\Controller }`, `type: attribute`, `exclude` de `../src/Controller/Admin/` et de `LocaleRootController.php`, **`prefix: { fr: /fr, en: /en, es: /es, nl: /nl }`**, `trailing_slash_on_root: false` ;
  - **administration** : `../src/Controller/Admin/`, sans préfixe (EasyAdmin reste chargé par `type: easyadmin.routes`, inchangé) ;
  - **racine** : `LocaleRootController` seul, sans préfixe.
- Chaque `#[Route]` public déclare ses chemins par langue : `#[Route(path: ['fr' => '/panier', 'en' => '/cart', 'es' => '/carrito', 'nl' => '/winkelwagen'], name: 'app_cart', methods: ['GET'])]`. Une route sans chemin localisé (accueil `/`) est dupliquée par le préfixe. Les `requirements` des paramètres (`id` UUIDv7, `slug`, `issue`) restent sur la route.
- **Noms de route** : Symfony enregistre `app_cart.fr`, `app_cart.en`…, mais à l'exécution `_route` vaut le nom canonique `app_cart` (voir Contexte). Conséquences :
  - `RegistrationRateLimitListener`, `PaymentRateLimitListener` et `FakePaymentSwitchListener` restent inchangés ; un test par langue le prouve ;
  - les gabarits et les contrôleurs continuent d'appeler `path('app_cart')` et `redirectToRoute('app_cart')` ; la langue vient du contexte ;
  - `security.yaml` garde `login_path: app_login`, `check_path: app_login`, `logout.path: app_logout`, `target` et `default_target_path: app_home` ;
  - `debug:router` affiche les noms suffixés : les tests et la documentation qui citent un nom de route doivent utiliser le nom canonique avec `_locale`.
- **`access_control`** par nom de route, plus par chemin (les chemins varient selon la langue) :
  - `{ route: '^app_(account|checkout|order_show|fake_payment|fake_payment_issue)$', roles: ROLE_USER }`
  - `{ path: ^/admin, roles: ROLE_ADMIN }`, inchangé.
  Les `#[IsGranted]` des contrôleurs restent la seconde barrière. Un test couvre chaque route protégée dans chaque langue.
- **Table des chemins** (les chemins fr sont les chemins actuels) :

| Route (canonique) | fr | en | es | nl |
|---|---|---|---|---|
| `app_home` | `/fr` | `/en` | `/es` | `/nl` |
| `app_catalogue` | `/fr/catalogue` | `/en/catalogue` | `/es/catalogo` | `/nl/catalogus` |
| `app_catalogue_category` | `/fr/catalogue/{slug}` | `/en/catalogue/{slug}` | `/es/catalogo/{slug}` | `/nl/catalogus/{slug}` |
| `app_product_show` | `/fr/produit/{id}` | `/en/product/{id}` | `/es/producto/{id}` | `/nl/product/{id}` |
| `app_cart` | `/fr/panier` | `/en/cart` | `/es/carrito` | `/nl/winkelwagen` |
| `app_checkout` | `/fr/commande` | `/en/checkout` | `/es/pedido` | `/nl/bestellen` |
| `app_order_show` | `/fr/commande/{id}` | `/en/order/{id}` | `/es/pedido/{id}` | `/nl/bestelling/{id}` |
| `app_fake_payment` | `/fr/paiement/{id}` | `/en/payment/{id}` | `/es/pago/{id}` | `/nl/betaling/{id}` |
| `app_fake_payment_issue` (POST) | `/fr/paiement/{id}/{issue}` | `/en/payment/{id}/{issue}` | `/es/pago/{id}/{issue}` | `/nl/betaling/{id}/{issue}` |
| `app_login` | `/fr/connexion` | `/en/login` | `/es/iniciar-sesion` | `/nl/inloggen` |
| `app_logout` (POST) | `/fr/deconnexion` | `/en/logout` | `/es/cerrar-sesion` | `/nl/uitloggen` |
| `app_register` | `/fr/inscription` | `/en/register` | `/es/registro` | `/nl/registreren` |
| `app_account` | `/fr/compte` | `/en/account` | `/es/cuenta` | `/nl/account` |

  Les valeurs de `{issue}` (constantes de `FakePaymentGateway`) et les paramètres de requête (`sort`, `page`, `rare`) ne sont pas traduits : ce sont des identifiants techniques, liés aux jetons CSRF et à `CatalogueQuery`.
- **Racine `/`** : `App\Controller\LocaleRootController` (route `app_root`) répond **302** vers `app_home` dans la langue donnée par `Request::getPreferredLanguage(Locales::SUPPORTED)` (`fr` par défaut), avec `Vary: Accept-Language`, sans cookie ni session.
- **Anciennes URL sans préfixe** : 404, sans redirection. Le site n'a jamais été publié, et une 404 révèle dans les tests tout lien en dur oublié.
- **Composants Live** : une seule route, `prefix: '/{_locale}/_components'` avec `requirements: { _locale: '%app.locale_requirement%' }` (chemin technique, non traduit). L'URL `data-live-url-value` est générée avec la locale du contexte, donc chaque requête Live est rendue dans la langue de la page. Aucune `LiveProp` n'utilise `url: true` : `LiveUrlSubscriber` n'est pas concerné.
- **Locale des pages d'erreur** : `App\EventListener\LocaleFromPathListener` (`kernel.request`, priorité 33, avant le `RouterListener`) applique `Request::setLocale()` quand le premier segment du chemin est une langue prise en charge. Une 404 sur `/en/xyz` s'affiche en anglais, une 404 hors préfixe en français.
- **URL générées hors requête HTTP** (commandes, worker) : toujours passer `_locale` explicitement. Aucune n'existe aujourd'hui (l'email ne contient pas de lien).

### 3. Sélecteur de langue

- Fonction Twig `locale_switch_url(locale)` dans `App\Twig\LocaleSwitchExtension`, adossée au service `App\I18n\AlternateUrlGenerator` :
  1. route courante = `_route` (canonique), paramètres = `_route_params` ;
  2. paramètres de remplacement par langue, s'il y en a : attribut de requête `_alternate_route_params` (tableau `locale => [paramètre => valeur]`), posé par le contrôleur ; seul `CatalogueController::category()` en pose (slug de la catégorie dans chaque langue) ;
  3. `generate(route, params + remplacements[locale] + ['_locale' => locale])`, en conservant la chaîne de requête (filtres et page du catalogue) ;
  4. sans route nommée (page d'erreur) ou pour une route POST : `app_home` de la langue.
- Rendu : quatre liens sans JavaScript, nom de chaque langue dans sa propre langue (`Languages::getName(l, l)`), `aria-current` et `lang`/`hreflang` sur chaque lien. Dans `<head>` : `<html lang="{{ app.request.locale }}">`, un `<link rel="alternate" hreflang>` par langue (mêmes URL) et `x-default` vers `/`.
- Le panier (session, clés UUID) et l'empreinte de commande ne dépendent pas de la langue : changer de langue en cours d'achat ne perd rien.

### 4. Traduction de l'interface

- **Format** : YAML imbriqué au **format ICU** (`translations/messages+intl-icu.{fr,en,es,nl}.yaml`, `validators+intl-icu.{…}.yaml`). Pluriels (`{count, plural, one {…} other {…}}`) et paramètres nommés (`{name}`).
- **Clés abstraites** en `snake_case`, hiérarchisées par écran ou fonction : `common.*`, `nav.*`, `home.*`, `catalogue.*`, `product.*`, `cart.*`, `checkout.*`, `order.*`, `payment.*`, `account.*`, `security.*`, `registration.*`, `email.*`, `error.*`, `rate_limit.*`, `locale.*`. Le catalogue `fr` reprend le texte actuel **à l'identique** : les tests existants sont le garde-fou de non-régression.
- **Domaines** : `messages`, `validators` (contraintes vues côté boutique), `security` (catalogue fourni par Symfony, réutilisé si besoin).
- **Messages produits par le code** :
  - les services et les exceptions destinés au client (`CartService`, `CartChangedException`, `EmptyCartException`, `OrderBlockedException`, `PaymentResult::$reason`) portent des `TranslatableMessage` (clé et paramètres) ou des clés ;
  - `OrderGuardSubscriber` crée ses `TransitionBlocker` avec une clé, un code et des paramètres ; la traduction se fait à l'affichage ;
  - les contrôleurs et les composants traduisent **au moment de l'ajout** (`TranslatorInterface` injecté) : les flash restent des chaînes en session, les `LiveProp` (`notices`, `message`) des chaînes ;
  - `OrderStatus` et `ProductSort` implémentent `TranslatableInterface` (`order.status.<valeur>`, `catalogue.sort.<valeur>`).
  - **Règle** : tout texte vu côté boutique passe par une clé ; les textes réservés au back-office restent en français littéral (messages de `OrderTransitionHandler`, contraintes `LeafCategory`, `CategoryDepth`, `Assert` des entités du catalogue, journaux, console).
- **Validation** : messages des DTO publics (`RegistrationData`, `AddressData`, `CheckoutData`), `UniqueEntity` de `User`, `invalid_message` des formulaires publics → clés du domaine `validators`.
- **Formulaires et pays** : libellés en clés. `CountryType` suit la locale courante ; la liste restreinte de `PostalAddressType` et `CountryExtension` utilisent la locale courante et un tri par `\Collator`.
- **Montants** : `PriceFormatter::format(int $cents, ?string $locale = null)` reste **100 % entier**, avec une table de formats par langue (séparateurs, position du symbole ; euro unique). Locale par défaut : `LocaleSwitcher::getLocale()`. **`format_currency` et `NumberFormatter` sont interdits** (ils exigent un `float`).
- **Dates** : `twig/intl-extra` (`format_date`, `format_datetime`).
- **Pages d'erreur et de limitation** : `templates/bundles/TwigBundle/Exception/error404.html.twig` et `error403.html.twig` (héritent de la base), `error.html.twig` autonome (pas de dépendance à la base de données) ; pages de limitation et messages de connexion → clés.
- **Email de confirmation** : `TemplatedEmail::locale($order->getLocale())`, sujet traduit avec la locale de la commande, montants formatés dans cette langue ; le gabarit ne lit jamais `app.request`.

### 5. Contenu du catalogue : entités de traduction, le français reste sur l'entité

- **Le français reste dans les colonnes actuelles** de `Product` (`name`, `description`, `provenance`) et `Category` (`name`, `slug`, `description`) : langue de référence, obligatoire, validée comme aujourd'hui. Aucune donnée n'est déplacée.
- Nouvelles entités, pour `en`, `es` et `nl` seulement :
  - `ProductTranslation` (table `product_translation`) : `id` UUIDv7, `product` (`ManyToOne`, `ON DELETE CASCADE`), `locale` VARCHAR(5) (`Assert\Choice(Locales::TRANSLATED)`), `name` VARCHAR(255) NOT NULL, `description` TEXT NOT NULL, `provenance` VARCHAR(255) NULL ; unique `(product_id, locale)`.
  - `CategoryTranslation` (table `category_translation`) : `id` UUIDv7, `category` (`ON DELETE CASCADE`), `locale`, `name` VARCHAR(100) NOT NULL, **`slug` VARCHAR(120) NOT NULL** (même expression régulière que le slug français), `description` TEXT NULL ; unique `(category_id, locale)` et **unique `(locale, slug)`**.
  - Côté parent : `OneToMany(mappedBy, cascade: persist/remove, orphanRemoval: true, indexBy: 'locale', fetch: 'EAGER')` (chargement par lots, pas de N+1 sur les listes ni sur le menu).
- **Une traduction est complète ou absente** : nom et description obligatoires pour un produit ; nom et slug pour une catégorie. On n'affiche jamais une fiche moitié traduite.
- **Repli** : `getLocalizedName(string $locale)`, `getLocalizedDescription()`, `getLocalizedProvenance()` (produit), `getLocalizedName()`, `getLocalizedSlug()`, `getLocalizedDescription()` (catégorie) renvoient la traduction si elle existe, sinon le français. Une traduction sans provenance retombe sur la provenance française.
- **Twig** : `App\Twig\CatalogueTranslationExtension`, filtres `localized_name`, `localized_description`, `localized_provenance`, `localized_slug`, avec la locale lue par `LocaleSwitcher::getLocale()` (correct en page, en requête Live et dans l'email). Les gabarits publics écrivent `path('app_catalogue_category', {slug: category|localized_slug})`.
- **Produits** : ils n'ont **pas de slug** (URL `/{langue}/<produit>/{uuid}`) ; seul le segment de chemin est traduit. Ajouter un slug produit est une évolution possible, hors de cette étape.
- **Non traduits** : `makerName`, `yearMade`. `ProductImage.altText` reste en français : il est affiché en `fr` s'il est rempli ; dans les autres langues, le texte alternatif est construit à partir du nom traduit (`product.image_alt`).
- `__toString()` et la recherche du back-office restent sur le français.

### 6. Slugs de catégorie traduits : résolution, unicité, repli

- **Résolution** : service `App\Catalogue\CategorySlugResolver::resolve(string $slug, string $locale): ?CategorySlugMatch` (catégorie et indicateur « slug canonique » : oui ou non). Il remplace `#[MapEntity(mapping: ['slug' => 'slug'])]` dans `CatalogueController::category()`, qui reste mince :
  1. `fr` : `Category.slug = s` ; trouvé → canonique.
  2. autre langue `L` : `CategoryTranslation(locale = L, slug = s)` ; trouvée → canonique.
  3. sinon, `Category.slug = s` (slug français) : si la catégorie **a** une traduction en `L` → **301** vers son slug en `L` ; si elle **n'en a pas** → page affichée, le slug français étant alors le slug canonique en `L` (repli).
  4. sinon → 404. Le slug d'une autre langue étrangère (`/en/catalogue/violines`) donne une 404, sans redirection.
  La redirection 301 conserve la chaîne de requête. Elle ne vise que des URL du site générées par le routeur, donc sans risque de redirection ouverte.
- **Unicité** :
  - en base, unique `(locale, slug)` dans `category_translation` et unique `slug` dans `category` (existant) ;
  - en validation, contrainte de classe `App\Validator\UniqueLocalizedSlug` sur `Category` : un slug traduit en `L` ne doit pas être égal au slug français **d'une autre** catégorie, et un slug français ne doit pas être égal au slug traduit d'une autre catégorie, quelle que soit la langue. Sans cette règle, l'étape 3 pourrait rendre une catégorie inaccessible. Un slug traduit égal au slug français de la même catégorie est permis.
- **Sélecteur et liens** : `CatalogueController::category()` pose `_alternate_route_params` avec `getLocalizedSlug(l)` pour chaque langue ; tous les liens du menu et des fiches utilisent `|localized_slug`.
- **Génération** : dans le back-office, un slug traduit laissé vide est généré à partir du nom traduit par `AsciiSlugger(<langue>)->slug($name)->lower()` (voir § 8) ; dans les fixtures, les slugs sont écrits en clair dans le fichier de données, et un test vérifie leur format et leur unicité.

### 7. Commande : langue enregistrée, instantané dans cette langue

- `Order` reçoit **`locale` VARCHAR(5) NOT NULL DEFAULT 'fr'**, fixée au constructeur (`new Order($customer, $shipping, $billing, $locale = Locales::DEFAULT)`, `InvalidArgumentException` hors `SUPPORTED`), **sans setter**. Les commandes existantes prennent `fr`.
- `CheckoutController` transmet `$request->getLocale()` à `OrderPlacer::place($customer, $data, $locale)`.
- `OrderItem::snapshotOf()` copie **`$product->getLocalizedName($order->getLocale())`**, sans nouvelle colonne ni setter sur `OrderItem`.
- « Ma commande » et l'email affichent `productName` tel qu'archivé ; le back-office affiche la langue de la commande (lecture seule).

### 8. Back-office : onglets fixes par langue

- **Structure** (`FormField::addTab()` d'EasyAdmin 5 ; une fois les onglets utilisés, chaque champ de formulaire appartient à un onglet) :
  - Produit : onglet « Fiche (français) » (tous les champs actuels, inchangés), puis « Anglais », « Espagnol », « Néerlandais », toujours présents ;
  - Catégorie : « Français (référence) » (nom, slug, parent, position, description), puis les trois mêmes onglets.
- **Champs d'un onglet de langue** : un seul champ composé et **non mappé** par langue : `Field::new('translation_en')->setFormType(ProductTranslationFormType::class)->setFormTypeOptions(['mapped' => false, 'locale' => 'en', 'data' => …, 'constraints' => [new Assert\Valid()]])->onlyOnForms()`. Son `data_class` est un objet de formulaire `App\Form\Admin\Model\ProductTranslationInput` (respectivement `CategoryTranslationInput`), avec les propriétés `name`, `description`, `provenance` (ou `name`, `slug`, `description`). Cet objet est **mutable**, car le composant Form doit pouvoir l'écrire ; ce n'est pas un DTO de requête au sens de CLAUDE.md § 5. Les valeurs initiales viennent de la traduction existante (`Input::fromTranslation(?ProductTranslation)`), lue dans `configureFields()` à partir de l'entité du contexte (vide en création).
- **Règle « tout ou rien »** : contrainte de classe sur l'objet de saisie. Si tous les champs sont vides, la langue est **absente**. S'ils sont partiellement remplis, erreur sur l'onglet (« Renseignez au moins le nom et la description, ou videz l'onglet »). Le slug traduit vide est généré à partir du nom (§ 6), puis validé (format, `UniqueLocalizedSlug`).
- **Application à l'entité** : service `App\Service\Admin\CatalogueTranslationSynchronizer::apply(Product|Category $entity, string $locale, Input $input)` :
  - langue vide et traduction existante → retrait de la collection (`orphanRemoval`) ;
  - langue complète → création ou mise à jour de la traduction ;
  - s'il y a un changement, `Product::touch()`.
  Il est appelé par un écouteur `FormEvents::POST_SUBMIT` ajouté au formulaire racine dans `createNewFormBuilder()` et `createEditFormBuilder()` (déjà surchargé pour la version), **avec une priorité supérieure à celle du `ValidationListener`**. Ainsi, la validation de l'entité (`Assert\Valid` sur les traductions, `UniqueLocalizedSlug`) porte sur l'état final. Une langue partiellement saisie n'est pas appliquée : l'erreur de l'objet de saisie suffit.
- **Verrou optimiste** : une modification qui ne touche que les traductions ne modifierait pas la ligne `product`, et Doctrine ne vérifierait ni n'incrémenterait `version`. `touch()` change `updatedAt`, ce qui force l'`UPDATE` de `product` avec la vérification de version. Le contrôle existant de la version attendue (champ caché) reste en place. Un test : deux formulaires ouverts sur la même version, le premier ne change qu'une traduction, le second est refusé.
- **Index** : colonne « Traductions » (ex. `EN ES —`) pour repérer les fiches incomplètes ; la page de détail affiche les traductions (gabarit dédié).
- `OrderCrudController` : champ « Langue » en lecture seule. Le back-office reste en français (`/admin` sans `_locale`).

### 9. Migration et données de démo

- **Une migration** : création de `product_translation` et `category_translation` (UUID binaires, FK `ON DELETE CASCADE`, index uniques `(product_id, locale)`, `(category_id, locale)`, `(locale, slug)`), ajout de `orders.locale` avec `DEFAULT 'fr'`. **Aucune reprise de données** ; `down()` supprime les tables et la colonne.
- Fixtures : fichier de données `src/Story/data/catalogue_translations.php` (16 catégories par slug français → nom, slug et description en `en`/`es`/`nl` ; 52 produits par nom français → nom, description, provenance), lu par `CategoryStory` et `ProductStory`. `ProductFactory` et `CategoryFactory` acceptent un attribut `translations` ; par défaut, aucune. Des tests vérifient la complétude (3 traductions par fiche de démo) ainsi que le format et l'unicité des slugs (règle de § 6). Les commandes de démo reçoivent des locales variées (au moins une `en`, une `nl`).

### 10. Invariants préservés

- Montants : `int` en centimes ; formatage par langue sans aucun `float`.
- UUIDv7 pour les deux nouvelles entités ; UUID dans les URL publiques des produits et des commandes.
- `OrderItem` immuable : aucune colonne ni setter ajouté.
- Workflow `order_process` : places, transitions et événements inchangés ; seuls les messages des `TransitionBlocker` deviennent des clés. L'email reste envoyé après le commit.
- `PaymentGatewayInterface` inchangée ; `PaymentResult::$reason` devient une clé de traduction, affichée telle quelle si elle est inconnue.
- CSRF (identifiants de jetons inchangés), rôles, limiteurs, verrous pessimiste et optimiste : inchangés.

## Alternatives écartées

- **Paramètre `/{_locale}` avec des chemins identiques dans toutes les langues** (première version de cet ADR) : plus simple, mais incompatible avec le choix de chemins traduits.
- **Préfixe `/{_locale}` combiné à des chemins localisés** : redondant ; la route localisée porte déjà `_locale` en valeur par défaut et en exigence, et le préfixe par langue (`{fr: /fr, …}`) est le mécanisme prévu par Symfony.
- **Chemins traduits déclarés dans un YAML central** : sort les chemins des contrôleurs et fait un second endroit à tenir à jour ; les attributs restent la convention du projet.
- **`access_control` par expression de chemins** (`^/(fr/compte|en/account|…)`) : 4 × 4 chemins à tenir synchronisés avec les attributs ; l'option `route` suit le nom canonique.
- **Redirection 301 depuis le slug d'une autre langue étrangère** : coût de recherche dans toutes les langues pour un cas qui n'apparaît pas avec le sélecteur ; 404.
- **Toujours accepter le slug français sans rediriger** : deux URL pour la même page dans une langue (contenu dupliqué) ; la 301 vers l'URL canonique est préférée quand la traduction existe.
- **Toutes les langues, français compris, dans les tables de traduction** : données à déplacer, validation « fr obligatoire » à écrire à la main, jointures pour la recherche du back-office et pour `__toString()`.
- **Colonnes JSON, Gedmo Translatable, KnpLabs DoctrineBehaviors** : pas de contrainte par langue (JSON) ; table générique sans clé étrangère ni UUID et locale injectée par écouteur (Gedmo) ; traits imposés et compatibilité PHP 8.5 / ORM 3.8 non garantie (Knp). Aucun ne fournit d'onglets EasyAdmin.
- **Locale courante injectée dans l'entité (postLoad)** : ferait traduire `getName()` dans l'instantané et le back-office ; accesseurs explicites préférés.
- **Back-office en `CollectionField` libre** (première version) : écarté par l'utilisateur au profit d'onglets fixes.
- **Onglets construits avec des propriétés virtuelles sur l'entité** (`getNameEn()`, `setNameEn()`… ou `property_path: translations[en].name`) : douze accesseurs de formulaire dans le modèle, ou écriture d'index impossible quand la traduction n'existe pas encore ; l'objet de saisie non mappé garde l'entité propre.
- **Instantané en français + nom traduit du produit vivant**, ou **quatre noms dans `OrderItem`** : casse l'archive ou ajoute des colonnes inutiles.
- **XLIFF** et **phrases françaises comme clés** : voir la version proposée ; YAML ICU à clés abstraites retenu.

## Conséquences

- Toutes les URL publiques changent : environ 160 URL en dur dans `tests/` passent en `/fr/…` (les chemins français ne changent pas, seul le préfixe s'ajoute) ; `ActionLiveTrait` lit l'URL Live dans `data-live-url-value`. De nouveaux tests couvrent les chemins `en`, `es`, `nl`.
- Toute nouvelle route publique doit déclarer ses quatre chemins ; un test parcourt le routeur et échoue si une route publique n'existe pas dans les quatre langues.
- `debug:router` liste quatre routes par route publique (`app_cart.fr`…).
- Nouvelle dépendance : `twig/intl-extra`.
- Deux tables et une colonne ; `docs/architecture/database-schema.md` et `overview.md` à mettre à jour.
- Charge de rédaction : environ 300 à 400 clés d'interface × 4 langues, 68 fiches de démo × 3 langues, 13 routes × 3 chemins. Rédaction par Claude, relecture par l'utilisateur.
- La CI ajoute `lint:translations` et `debug:translation <langue> --only-missing` pour chaque langue ; un test PHPUnit vérifie que `en`, `es`, `nl` ont exactement les clés de `fr`.
- Vigilance : ne jamais filtrer une collection chargée par jointure (`WITH tr.locale = …`), car Doctrine la considérerait complète ; `fetch: EAGER` charge aussi les traductions dans le back-office et dans le panier (au plus trois lignes par fiche).

## Plan d'implémentation (lots)

Ordre : 1 → 2 → 3 et 4 (fichiers distincts, parallélisables) → 5 → 6 → 7 → 8 → 9 → 10. Une seule suite PHPUnit à la fois (base `app_test` partagée).

1. **Socle de routage** — `dev-symfony`, puis `testeur`.
   - `dev-symfony` : `enabled_locales`, `fallbacks`, `App\I18n\Locales`, imports à préfixe localisé, chemins localisés sur tous les `#[Route]` publics (table du § 2), `LocaleRootController`, route Live `/{_locale}/_components`, `LocaleFromPathListener`, `access_control` par route, sélecteur de langue (`AlternateUrlGenerator`, sans les slugs à ce stade), `lang` et `hreflang`, `composer require twig/intl-extra`.
   - `testeur` : URL des tests passées en `/fr/…`, `ActionLiveTrait`.
   - *Critères* : `debug:router` ne montre sans préfixe que `/`, `/admin…`, `/media…` et les routes de dev ; chaque route publique existe en 4 langues ; tous les tests existants passent ; `/` → 302 selon `Accept-Language` ; les limiteurs et l'interrupteur du paiement factice fonctionnent sous `/en/…`.
2. **Extraction de l'interface en `fr`** — `dev-symfony`. *Critères* : rendu français identique (tests existants verts sans changer leurs assertions de texte) ; `debug:translation fr --only-missing` à 0.
3. **Catalogues `en`, `es`, `nl` de l'interface** — `dev-symfony`. *Critères* : test de parité des clés, `lint:translations`, `debug:translation {en,es,nl} --only-missing` à 0.
4. **Modèle et migration** — `dev-symfony`, puis `migrations`.
   - `dev-symfony` : entités de traduction, accesseurs localisés, filtres Twig, `Order::$locale`, `OrderPlacer`, `snapshotOf`, email, `CategorySlugResolver`, `UniqueLocalizedSlug`, sélecteur avec slugs, liens en `|localized_slug`.
   - `migrations` : génération et relecture de la migration.
   - *Critères* : `doctrine:migrations:migrate` puis retour arrière sans erreur, `doctrine:schema:validate` OK, commandes existantes en `fr`, pas de N+1 sur le catalogue ni sur le menu (profileur).
5. **Back-office à onglets** — `dev-symfony` : onglets, types et objets de saisie, `CatalogueTranslationSynchronizer`, écouteurs `POST_SUBMIT`, génération du slug, colonne de complétude, détail, langue de la commande. *Critères* : créer, modifier et vider une langue ; saisie partielle refusée avec l'erreur sur l'onglet ; slug en double refusé (même langue, et contre un slug français) ; verrou optimiste déclenché par une modification de traduction seule.
6. **Données de démo** — `dev-symfony` : fichier de traductions (avec slugs), factories, stories, commandes multilingues. *Critères* : `doctrine:fixtures:load -n` OK ; tests de complétude et d'unicité des slugs.
7. **Tests** — `testeur` :
   - routage, racine et chemins par langue ;
   - sélecteur (même page, slug traduit, filtres conservés) ;
   - 301 du slug français vers le slug traduit, repli sur le slug français sans traduction, 404 pour un slug d'une autre langue ;
   - `access_control` dans chaque langue ; Live sous `/es` ;
   - repli français d'un produit non traduit ;
   - instantané en `es` ; email en `nl` (sujet, montants, `locale`) ;
   - pages 404, 403 et 429 par langue ;
   - parité des catalogues ; concordance des listes de langues.
8. **Audit ciblé** — `auditeur-securite` (recommandé) : `access_control` par route, absence de redirection ouverte (racine et 301 des slugs), pas de contournement par une URL sans préfixe, locales bornées.
9. **Documentation** — `redacteur-docs` : `overview.md`, `database-schema.md`, `README.md`.
10. **`verificateur`** : tests, linters (dont `lint:translations`), PHPStan, CS-Fixer.

## Questions ouvertes (avis de l'utilisateur)

1. **Table des chemins traduits** (§ 2) : la valider ou la corriger, en particulier `es` (`/pedido` pour le passage en caisse, `/iniciar-sesion`) et `nl` (`/bestellen`, `/winkelwagen`).
2. **Paramètres de requête** (`sort=price_asc`, `rare`, `page`) et valeurs de `{issue}` du paiement factice : rester non traduits (proposé) ?
3. **Slug pour les produits** (ex. `/en/product/{uuid}-baroque-violin`) : hors de cette étape (proposé), ou à prévoir ?

## Révision du 2026-12-10 (état du code final)

- **Auteur** : agent `architecte`
- **Base** : branche `feature_16_i18n_suivi` (après la fusion de `feature_15_translate` dans `main`, PR #3), avec deux changements en cours sur cette branche et considérés comme acquis : déconnexion en POST seulement, et vérification des traductions dans la CI.
- **Portée** : cette section consigne les écarts entre les §§ 1 à 10 ci-dessus et le code livré. Elle ne revient sur aucun choix de l'utilisateur. Les sections précédentes restent la trace de la décision acceptée le 2026-12-09.

### R1. `access_control` : expression de préfixe sur le nom de route (amende § 2)

- **Code** (`config/packages/security.yaml`) :
  - `{ path: ^/admin, roles: ROLE_ADMIN }` ;
  - `{ route: '^app_(account|checkout|order_|fake_payment)', roles: ROLE_USER }`.
- La règle porte bien sur le **nom de route canonique**, et non sur le chemin : elle vaut pour les quatre langues. L'écart avec le § 2 est ailleurs : l'expression **n'est pas ancrée par `$`** et `order_` remplace `order_show`. Elle protège donc d'office toute future route dont le nom commence par `app_account`, `app_checkout`, `app_order_` ou `app_fake_payment` : en cas d'oubli, l'accès est refusé (ce choix vient de l'audit du lot 8).
- **Règle de nommage qui en découle** : une route publique accessible sans connexion ne doit jamais porter l'un de ces préfixes. Une route protégée dont le nom ne commence par aucun d'eux doit étendre l'expression ; son `#[IsGranted]` reste la seconde barrière.
- `tests/Controller/SecuriteI18nTest.php` vérifie chaque route protégée dans chaque langue.

### R2. Déconnexion : POST seulement, jeton CSRF (amende § 2, table des chemins)

- `app_logout` est déclarée avec `methods: ['POST']`, et le pare-feu a `logout.enable_csrf: true` (jeton `logout`). Le formulaire de l'en-tête (`base.html.twig`) envoie le jeton en POST.
- **GET** : le routeur ne trouve pas la route pour cette méthode, donc le `LogoutListener` ne s'applique pas (`HttpUtils::checkRequestPath()` échoue) et la réponse est **405**. La session reste ouverte.
- **POST sans jeton valide** : `LogoutException`, interceptée par `App\EventListener\LogoutRefusedListener`, qui redirige vers `app_home` avec le message flash `security.logout_refused`. La session reste ouverte.
- Tests dans les quatre langues (`tests/Controller/SecurityTest.php`).

### R3. `PriceFormatter` : `number_format()` sur un entier (précise § 4 et § 10)

- **Code** : `number_format(intdiv(abs($cents), 100), 0, '', <séparateur>)`, puis les centimes par `% 100` et `str_pad`. Le paramètre `$num` de `number_format()` est typé `float`. PHP convertit donc implicitement l'`int` en `float` ; cet élargissement est permis même avec `strict_types=1`.
- **Pourquoi c'est conforme à l'invariant « aucun float pour les montants »** :
  - le `float` ne sert qu'au groupement des milliers d'une partie entière **déjà calculée en entiers**. Avec 0 décimale, aucune division ni aucun arrondi n'a lieu sur ce `float` ;
  - un `float` IEEE 754 représente exactement tout entier de valeur absolue ≤ 2^53 (≈ 9,007 × 10^15 euros). Les montants du projet sont bornés bien en deçà : colonnes `INT` (≤ 2 147 483 647 centimes), prix ≤ 500 000 000 centimes, commande ≤ 2 000 000 000 centimes. La marge dépasse un facteur 10^6 ;
  - les centimes ne passent jamais par un `float`.
- **Limite connue, sans effet** : `abs(PHP_INT_MIN)` renvoie un `float`, que `intdiv()` refuserait en mode strict. Ce cas ne peut pas se produire avec les bornes ci-dessus.
- **Alternative écartée** : grouper les milliers à la main (`strrev`, `str_split`, `implode`). On n'utiliserait plus aucun `float`, mais le code serait plus long, pour un gain nul dans ces bornes. Si un jour les montants pouvaient dépasser 2^53 euros (hors de question avec des colonnes `INT`), ce choix serait à revoir.
- **Langue** : `format(int $cents, ?string $locale = null)`. `null` ou une langue inconnue donnent le format **français**, et non `LocaleSwitcher::getLocale()` comme le prévoyait le § 4. La langue est toujours passée par l'appelant :
  - filtre Twig `price` (`PriceExtension`, `LocaleSwitcher`) ;
  - email (`Order::getLocale()`) ;
  - `App\I18n\TranslatablePrice` (langue du traducteur, pour le plafond de commande passé en paramètre ICU).
  `format_currency` et `NumberFormatter` restent interdits.

### R4. Messages du back-office : domaine `validators`, fichier `translations/admin/` en français seul (amende § 4)

- Le § 4 prévoyait des messages en **français littéral** pour les contraintes du back-office. Dans le code (choix de l'utilisateur du 2026-12-10), ce sont des **clés `validation.admin.*`** :
  - `LeafCategory`, `CategoryDepth`, `UniqueLocalizedSlug` ;
  - attributs `Assert` de `Product`, `Category`, `ProductImage`, `ProductTranslation` et `CategoryTranslation`.
- Ces clés sont dans `translations/admin/validators+intl-icu.fr.yaml`, **dans le domaine `validators`** : les contraintes Symfony n'acceptent pas de domaine propre. Ce fichier est chargé par le parcours récursif de `translator.default_path`, sans configuration supplémentaire.
- Il n'existe qu'en **français**. Pour en, es et nl, `translator.fallbacks: [fr]` sert de repli ; de toute façon, `/admin` est servi en `fr`.
- `TranslationParityTest` l'exclut de la parité ; `testLesMessagesDuBackOfficeSontEnFrancaisSeulement` vérifie qu'il reste en français seul.
- Les messages de succès de `OrderTransitionHandler`, les journaux et la console restent en français littéral, comme prévu.

### R5. CI : vérification des traductions (précise « Conséquences »)

- `.github/workflows/ci.yml` lance `php bin/console lint:translations`, puis `.github/scripts/check-translations.sh`.
- Ce script lance `debug:translation <langue> --only-missing --domain=<domaine>` pour les 4 langues et les domaines `messages` et `validators`. Il interprète les codes de retour : 0 si rien ne manque, 65 si des clés manquent (elles sont alors filtrées), tout autre code fait échouer la CI. Il **exclut les clés `^validation\.admin\.`** (R4). Le domaine `EasyAdminBundle` (vendor) n'est pas vérifié.
- La parité des clés et des paramètres ICU reste aussi vérifiée par PHPUnit (`TranslationParityTest`).

### R6. Dates : format fixe `d/m/Y` (écart au § 4, à valider)

- Le § 4 prévoyait `format_date` et `format_datetime` (`twig/intl-extra`). Le code affiche les dates avec `|date('d/m/Y')` et `|date('H:i')` (`order/show.html.twig`, `account/index.html.twig`), donc **au même format dans les quatre langues**. Aucune date ne figure dans l'email.
- `twig/intl-extra` est installé, mais aucun filtre de cette extension n'est utilisé aujourd'hui.
- Pas d'erreur fonctionnelle : `d/m/Y` est usuel en fr, es et nl, mais ambigu pour une partie des lecteurs anglophones. **Choix à faire par l'utilisateur** (voir R12).

### R7. Slugs de catégorie : la 301 ne conserve que les paramètres connus (précise § 6)

- Le résolveur suit le § 6 : en fr, le slug français ; ailleurs, le slug traduit, puis le slug français (301 si la catégorie a une traduction dans la langue, page affichée sinon), sinon 404.
- La redirection 301 ne recopie pas toute la chaîne de requête. Elle reconstruit seulement les paramètres **validés par le DTO** `CatalogueQuery` (`sort`, `rare`, et `page` si elle est supérieure à 1), plus `slug` et `_locale`. Toute autre clé est abandonnée. Ce comportement est plus strict que le § 6, sans risque de redirection ouverte.

### R8. Sélecteur de langue et `hreflang` (précise § 3)

- Le sélecteur s'appuie sur `locale_switch_url(locale, withQuery = true)`, complétée par les fonctions `supported_locales()` et `locale_name()` (`Languages::getName(l, l)`, avec une majuscule initiale).
- `AlternateUrlGenerator` ne reprend que les paramètres de requête de la liste blanche `QUERY_PARAMETERS` (`sort`, `page`, `rare`), et seulement les valeurs scalaires.
- Les liens `<link rel="alternate" hreflang>` sont générés **sans chaîne de requête** (`withQuery = false`).
- Pour un lien vers une autre langue, la route cible doit exister dans cette langue et accepter GET. Sinon, le lien pointe vers `app_home` dans cette langue.

### R9. Ajouts non prévus par le § 1 et le § 5

- `App\I18n\Locales` contient aussi :
  - `BACK_OFFICE_LABELS`, qui inclut `fr => Français` ;
  - `normalize(?string)`, qui ramène toute valeur à une langue prise en charge (`fr` par défaut).
- `App\I18n\CurrentLocale` (choix du 2026-12-10) donne la langue de la requête (`_locale`, fixée côté serveur), bornée à `SUPPORTED`, avec un repli sur `fr`. Il est utilisé par `CartService` pour les avis du panier ; aucune valeur venant du client n'y est lue.
- Twig fournit aussi une fonction `product_image_alt()`, en plus des filtres `localized_*` : elle renvoie `altText` en fr s'il est rempli, sinon la clé `product.image_alt` avec `{name}`.
- Le gabarit de l'email reçoit `locale` dans son contexte, pour `<html lang>`. Il ne lit toujours pas `app.request`.

### R10. Back-office : erreurs dans l'onglet de la langue (précise § 8)

- Le synchroniseur `CatalogueTranslationSynchronizer::synchronizeForm()` est branché sur `POST_SUBMIT` avec la **priorité 10**, donc avant le `ValidationListener` (priorité 0).
- `App\Controller\Admin\TranslationTabsErrorMappingTrait` construit l'option `error_mapping` du formulaire racine :
  - `translations[<langue>].<champ>` → champ `translation_<langue>.<champ>` ;
  - `translations[<langue>]` → sous-formulaire de l'onglet.
  Les champs sont les propriétés publiques de l'objet de saisie de l'onglet. Le haut du formulaire ne reçoit que les erreurs globales (choix de l'utilisateur du 2026-12-10). EasyAdmin signale l'onglet en erreur.
- Le slug traduit laissé vide est généré dans `CategoryTranslationInput`, par `AsciiSlugger(<langue>)`.

### R11. Points vérifiés conformes

- **Routage** : table des chemins du § 2, à l'identique ; trois imports dans `config/routes.yaml` ; `LocaleRootController` (302, `Vary: Accept-Language`) ; `LocaleFromPathListener` (priorité 33) ; route Live `/{_locale}/_components` ; 404 hors préfixe.
- **Modèle** : `ProductTranslation` et `CategoryTranslation` en UUIDv7, avec `ON DELETE CASCADE`, les index uniques prévus, et `fetch: EAGER` + `indexBy: locale`. Migration `Version20261210115610`. Les `description` sont en `LONGTEXT` : c'est la traduction par Doctrine du type `text` sur MariaDB, ce qui est conforme.
- **Commande** : `orders.locale` en `VARCHAR(5)`, valeur par défaut `fr`, fixée au constructeur sans setter. `OrderItem::snapshotOf()` copie `getLocalizedName($order->getLocale())`, sans nouvelle colonne. `CheckoutController` transmet `$request->getLocale()`. L'email utilise `TemplatedEmail::locale()`. Le back-office affiche la langue de la commande en lecture seule.
- **Données de démo** : `src/Story/data/catalogue_translations.php` ; commandes de démo en fr, en, es et nl.
- **Questions ouvertes** de fin de document : réglées par la décision du 2026-12-09 consignée dans `.claude/MEMORY.md`. La table des chemins est conservée, les paramètres de requête et `{issue}` ne sont pas traduits, et il n'y a pas de slug produit. Seule la relecture des traductions en, es et nl par l'utilisateur reste à faire.

### R12. Restes et choix à faire valider

- **Dates (R6)** : passer à `format_date` / `format_datetime` dans la langue de la page (petite modification de gabarits et de tests). Sinon, accepter le format fixe `d/m/Y` et retirer `twig/intl-extra`, qui ne sert à rien.
- **Audit lot 8, B2 (non traité)** : `PaymentProcessor` utilise encore `PaymentResult::$reason` directement comme clé de traduction (affichée telle quelle si elle est inconnue). La liste blanche de clés est reportée à l'intégration Stripe (M3), comme prévu.
