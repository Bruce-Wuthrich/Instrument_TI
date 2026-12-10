# Traduction : corrections du lot 4 (langue du panier, plafond via PriceFormatter, texte alternatif, OrderFactory)

- **Date** : 2026-12-10 13:55
- **Branche** : feature_15_translate

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | décisions de l'utilisateur reportées dans MEMORY.md, orchestration, fiche |
| dev-symfony | sonnet (Sonnet 5.5) | quatre corrections demandées par l'utilisateur, tests — OK (suites ciblées vertes ; pas de passage complet final) |
| verificateur | haiku (Haiku 5.5) | suite complète et contrôles — OK |

**Échecs et reprises** : pendant ses essais, `dev-symfony` a vu échouer ses nouveaux tests (corrigés) et une fois `UserCrudTest` (instable, dépend de l'ordre des lignes, sans lien) ; le passage complet de `verificateur` est vert sans relance.

## Fichier(s) modifié(s)

- `src/I18n/Locales.php` — modifié
- `src/I18n/CurrentLocale.php` — créé
- `src/I18n/TranslatablePrice.php` — créé
- `src/Workflow/BlockerMessageFactory.php` — créé
- `src/Workflow/OrderGuardSubscriber.php` — modifié
- `src/Service/CartService.php` — modifié
- `src/Service/Checkout/OrderPlacer.php` — modifié
- `src/Service/Payment/PaymentProcessor.php` — modifié
- `src/Factory/OrderFactory.php` — modifié
- `src/Twig/CatalogueTranslationExtension.php` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `tests/I18n/CurrentLocaleTest.php` — créé
- `tests/Factory/OrderFactoryLocaleTest.php` — créé
- `tests/Service/CartServiceTest.php` — modifié
- `tests/Workflow/OrderGuardSubscriberTest.php` — modifié
- `tests/Twig/CatalogueTranslationExtensionTest.php` — modifié
- `tests/Payment/PaymentProcessorTest.php` — modifié
- `tests/Service/Checkout/OrderPlacerTest.php` — modifié
- `documentation-dev/2026-12-10_13-55_Traduction-lot4-corrections.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Texte alternatif : clé `product.image_alt` (`{name}`) dans toutes les langues ; en fr, `altText` saisi reste prioritaire s'il est non vide (auparavant, sans `altText`, le nom seul était affiché en fr).
- Langue du panier : `Locales::normalize()` (bornée à fr/en/es/nl, repli fr) et service `CurrentLocale` (langue de la requête courante, côté serveur) ; `CartService` ne choisit plus la langue ; aucun paramètre, prop Live ni session pris en compte.
- `OrderFactory` : refuse toute langue hors fr/en/es/nl, `fr` par défaut ; un test par langue + défaut + refus.
- Plafond : `{max}` simple dans les 4 catalogues ; le blocage porte le montant en centimes (`MAX_ORDER_TOTAL_IN_CENTS`) ; `BlockerMessageFactory` le remplace par un `TranslatablePrice` formaté par `PriceFormatter` dans la langue d'affichage ; test comparé à `PriceFormatter` en fr/en/es/nl.

## Raison

Décisions de l'utilisateur du 2026-12-10 sur le lot 4 ; conformité à l'ADR 0006 §4 (formatage des montants 100 % entier).

## Vérification

`verificateur` : **OK** — 639 tests (3960 assertions), lints (container, twig 26, yaml 44, translations), `schema:validate` dev et test, 0 migration en attente, `debug:translation --only-missing --domain=messages` à 0 pour les 4 langues, PHPStan 0, CS-Fixer 0/177, `strict_types` partout, ni float ni `setStatus(`, aucun montant du plafond écrit en dur.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise », « Décisions », « Points ouverts ».

## Message de commit proposé

```
fix(i18n): langue de requête bornée pour le panier, plafond de commande formaté par PriceFormatter, texte alternatif par clé et langues de OrderFactory contrôlées
```
