# Suivi i18n, lot 1 : déconnexion en POST, vérification des traductions dans la CI, ADR 0006 révisée

- **Date** : 2026-12-10 21:25
- **Branche** : feature_16_i18n_suivi

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | orchestration (3 agents en parallèle), rédaction de la fiche, mise à jour de la mémoire, arrêt de la stack |
| dev-symfony | sonnet | `app_logout` restreinte à POST (GET → 405), 3 nouveaux tests dans les 4 langues ; suite OK (717 tests) |
| devops | sonnet | étapes CI `lint:translations` + script `check-translations.sh` (fr/en/es/nl × messages/validators, exclusion `validation.admin.*`) ; test négatif fait (clé nl retirée → échec, fichier restauré) |
| architecte | opus | ADR 0006 amendée (section « Révision du 2026-12-10 », R1 à R12) ; une phrase corrigée dans `overview.md` §9.8 |
| verificateur | haiku | OK : 717 tests / 5799 assertions, lints conteneur/Twig/YAML/traductions, script de parité, PHPStan 0, CS-Fixer 0, YAML de la CI valide |

**Échecs et reprises** : aucun (dev-symfony n'avait pas pu lancer CS-Fixer ; fait par verificateur, 0 fichier à corriger).

## Fichier(s) modifié(s)

- `src/Controller/SecurityController.php` — modifié
- `tests/Controller/SecurityTest.php` — modifié
- `.github/workflows/ci.yml` — modifié
- `.github/scripts/check-translations.sh` — créé (exécutable)
- `docs/devops/github-actions.md` — modifié
- `docs/architecture/decisions/0006-internationalisation.md` — modifié
- `docs/architecture/overview.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Déconnexion : `methods: ['POST']` sur `app_logout` ; un GET sur `/deconnexion`, `/en/logout`, `/es/cerrar-sesion`, `/nl/uitloggen` rend 405 et l'utilisateur reste connecté ; CSRF du firewall et `LogoutRefusedListener` inchangés (POST sans jeton ou avec un jeton invalide : flash + accueil). Tests : GET 405 (4 langues), POST sans jeton (4 langues), POST valide depuis `/en`.
- CI : `lint:translations` puis `.github/scripts/check-translations.sh`, qui interprète les codes 0 / 65 de `debug:translation --only-missing` et échoue seulement sur de vraies clés manquantes (exclusion des `validation.admin.*`, fr seulement ; les clés EasyAdmin du vendor ne sont pas concernées, car seuls `messages` et `validators` sont interrogés).
- ADR 0006 : révision R1 à R12. `access_control` par expression **sur le nom de route** (non ancrée : aucune route publique ne doit porter les préfixes `app_account`, `app_checkout`, `app_order_`, `app_fake_payment`) ; déconnexion POST + CSRF ; `number_format()` sur un entier accepté (exact sous 2^53) ; `translations/admin/` dans `validators` ; CI ; nouvel écart R6 (dates en `d/m/Y` partout) ; 301 des slugs avec seulement les paramètres validés ; sélecteur de langue ; ajouts non prévus ; onglets du back-office.

## Raison

Point 1 de la feuille de route décidée le 2026-12-10 (suivi i18n sur une même branche).

## Vérification

`verificateur` : **OK** (717 tests, 5799 assertions ; PHPStan 0 ; CS-Fixer 0 ; lints ; script de parité OK ; YAML de la CI valide). Non testé : l'exécution réelle sur GitHub Actions (garder le bit exécutable du script au commit).

## Mémoire

`.claude/MEMORY.md` : Point de reprise, À faire (CI traduction cochée, question des dates), Décisions (ADR 0006 amendée), Points ouverts (écarts ADR clos).

## Message de commit proposé

```
feat(i18n): déconnexion en POST seulement, vérification des traductions dans la CI et révision de l'ADR 0006
```
