# Traduction : lot 4 (modèle de traduction du catalogue, langue de la commande, migration)

- **Date** : 2026-12-10 13:20
- **Branche** : feature_15_translate

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | orchestration, contrôle de l'absence de suite PHPUnit en cours, fiche, MEMORY.md |
| dev-symfony | sonnet (Sonnet 5.5) | entités de traduction, résolveur de slugs, `UniqueLocalizedSlug`, `Order::$locale`, instantané et email localisés, filtres Twig, tests — OK (29 tests sans base, PHPStan, CS-Fixer, lints) |
| migrations | sonnet (Sonnet 5.5) | migration `Version20261210115610`, migrate / prev / migrate en dev, migrate en test, `schema:validate` — OK ; PHPUnit 612 tests verts |
| verificateur | haiku (Haiku 5.5) | tests, linters, schéma, migrations, traductions, PHPStan, CS-Fixer — OK |

**Échecs et reprises** :
- `migrations` : premier diff contenant aussi `product.version` (migration `Version20261208104722`, déjà committée, jamais appliquée sur la base de dev) ; fichier supprimé, migration manquante appliquée, diff régénéré.
- `verificateur` : `ps` absent du conteneur, deux suites lancées en parallèle sur `app_test` (1 erreur « table user doesn't exist » due à la collision) ; verdict établi sur une relance seule, verte. La base de test n'était pas migrée au départ, contrairement à l'annonce de `migrations` (Foundry l'a remise en phase).

## Fichier(s) modifié(s)

- `src/Entity/ProductTranslation.php` — créé
- `src/Entity/CategoryTranslation.php` — créé
- `src/Entity/Product.php` — modifié
- `src/Entity/Category.php` — modifié
- `src/Entity/Order.php` — modifié
- `src/Entity/OrderItem.php` — modifié
- `src/Catalogue/CategorySlugMatch.php` — créé
- `src/Catalogue/CategorySlugResolver.php` — créé
- `src/Controller/CatalogueController.php` — modifié
- `src/Controller/CheckoutController.php` — modifié
- `src/Service/Checkout/OrderPlacer.php` — modifié
- `src/Service/Payment/OrderConfirmationMailer.php` — modifié
- `src/Service/CartService.php` — modifié
- `src/Twig/CatalogueTranslationExtension.php` — créé
- `src/Validator/UniqueLocalizedSlug.php` — créé
- `src/Validator/UniqueLocalizedSlugValidator.php` — créé
- `src/Factory/ProductFactory.php` — modifié
- `src/Factory/CategoryFactory.php` — modifié
- `src/Factory/OrderFactory.php` — modifié
- `templates/base.html.twig` — modifié
- `templates/home/index.html.twig` — modifié
- `templates/catalogue/index.html.twig` — modifié
- `templates/product/show.html.twig` — modifié
- `templates/_partials/product_card.html.twig` — modifié
- `templates/_partials/product_image.html.twig` — modifié
- `templates/components/CartLiveComponent.html.twig` — modifié
- `templates/checkout/index.html.twig` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `translations/admin/validators+intl-icu.fr.yaml` — modifié
- `migrations/Version20261210115610.php` — créé
- `tests/Entity/TraductionCatalogueTest.php` — créé
- `tests/Entity/OrderLocaleTest.php` — créé
- `tests/Twig/CatalogueTranslationExtensionTest.php` — créé
- `tests/Validator/UniqueLocalizedSlugValidatorTest.php` — créé
- `tests/Controller/CatalogueSlugTraduitTest.php` — créé
- `tests/Service/Checkout/OrderPlacerLocaleTest.php` — créé
- `tests/Service/OrderConfirmationMailerTest.php` — modifié
- `tests/Service/CartServiceTest.php` — modifié
- `documentation-dev/2026-12-10_13-20_Traduction-lot4-modele-et-migration.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- `ProductTranslation` et `CategoryTranslation` (UUIDv7, FK `ON DELETE CASCADE`, uniques `(product_id, locale)`, `(category_id, locale)`, `(locale, slug)`), collections `indexBy: locale`, `EAGER`, `orphanRemoval` ; accesseurs localisés avec repli sur le français.
- `CategorySlugResolver` : slug traduit canonique, 301 du slug français vers le slug traduit (query string conservée), repli sur le slug français sans traduction, 404 sinon ; sélecteur de langue avec slugs traduits.
- `UniqueLocalizedSlug` (messages dans `translations/admin/`, fr seulement).
- `Order::$locale` (défaut `fr`, sans setter), `OrderPlacer::place(..., $locale)`, instantané `OrderItem` et email de confirmation dans la langue de la commande.
- Filtres Twig `localized_*` et fonction `product_image_alt` ; clé `product.image_alt` dans les 4 catalogues.
- Migration : deux tables, `orders.locale VARCHAR(5) DEFAULT 'fr'`, `down()` symétrique, aucune reprise de données.

## Raison

Lot 4 de l'ADR 0006 : contenu du catalogue traduisible et langue enregistrée sur la commande.

## Vérification

`verificateur` : **OK** — 612 tests (3928 assertions), lints (container, twig 26, yaml 44, translations), `schema:validate` dev et test, 0 migration en attente, `debug:translation --only-missing --domain=messages` à 0 pour les 4 langues, PHPStan 0, CS-Fixer 0/172, `strict_types` partout, ni float ni `setStatus(`.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » et « Points ouverts ».

## Message de commit proposé

```
feat(i18n): modèle de traduction du catalogue (ProductTranslation, CategoryTranslation), slugs de catégorie traduits, langue de la commande et migration
```
