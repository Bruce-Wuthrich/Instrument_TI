# Traduction : lot 3 (catalogues en, es, nl), plafond de commande en paramètre, messages du back-office isolés

- **Date** : 2026-12-10 12:39
- **Branche** : feature_15_translate

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | décisions de l'utilisateur reportées dans MEMORY.md, orchestration, fiche |
| dev-symfony | sonnet (Sonnet 5.5) | catalogues en/es/nl, fichier back-office fr seul, plafond en paramètre ICU, test de parité — OK (583 tests) |
| verificateur | haiku (Haiku 5.5) | tests, linters, traductions, PHPStan, CS-Fixer, strict_types / float — OK |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `translations/messages+intl-icu.en.yaml` — créé
- `translations/messages+intl-icu.es.yaml` — créé
- `translations/messages+intl-icu.nl.yaml` — créé
- `translations/validators+intl-icu.en.yaml` — créé
- `translations/validators+intl-icu.es.yaml` — créé
- `translations/validators+intl-icu.nl.yaml` — créé
- `translations/admin/validators+intl-icu.fr.yaml` — créé
- `translations/validators+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `src/Workflow/OrderGuardSubscriber.php` — modifié
- `tests/I18n/TranslationParityTest.php` — créé
- `tests/Workflow/OrderGuardSubscriberTest.php` — modifié
- `tests/Service/Checkout/OrderPlacerLimitesTest.php` — modifié
- `tests/Controller/CheckoutTest.php` — modifié
- `documentation-dev/2026-12-10_12-39_Traduction-lot3-catalogues-en-es-nl.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Catalogues en, es, nl de l'interface publique : 188 clés `messages` et 32 `validators` par langue, mêmes clés que fr.
- Messages du back-office (`validation.admin.*`, 32 clés) déplacés dans `translations/admin/validators+intl-icu.fr.yaml`, fr seulement. Les contraintes en attribut ne permettent pas de domaine propre (domaine du validateur global) : domaine `validators` conservé, fichier distinct ; repli `fr` pour /admin.
- Plafond de commande : `TransitionBlocker` reçoit `max = intdiv(MAX_ORDER_TOTAL_IN_CENTS, 100)` (entier) ; message ICU `{max, number, ::currency/EUR precision-integer}` dans les 4 langues ; seule source de vérité : `OrderGuardSubscriber::MAX_ORDER_TOTAL_IN_CENTS`.
- `TranslationParityTest` : parité des clés et des noms de paramètres ICU pour les fichiers publics ; vérifie que le back-office n'existe qu'en fr. Test du plafond en fr, en, nl. Deux tests normalisent les espaces insécables du montant formaté.

## Raison

Lot 3 de l'ADR 0006 et décisions de l'utilisateur du 2026-12-10 (back-office en français seul, plafond sans montant en dur).

## Vérification

`verificateur` : **OK** — 583 tests (3806 assertions), `lint:container`, `lint:twig` (26), `lint:yaml` (44), `lint:translations`, `debug:translation --only-missing --domain=messages` à 0 pour fr/en/es/nl, `--domain=validators` à 0 pour fr et 21 clés `validation.admin.*` seulement pour en/es/nl (attendu), PHPStan 0, CS-Fixer 0/158, `strict_types` présent et aucun float.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise », « Décisions », « Points ouverts ».

## Message de commit proposé

```
feat(i18n): catalogues en, es, nl de l'interface publique, plafond de commande en paramètre ICU et messages du back-office isolés en français
```
