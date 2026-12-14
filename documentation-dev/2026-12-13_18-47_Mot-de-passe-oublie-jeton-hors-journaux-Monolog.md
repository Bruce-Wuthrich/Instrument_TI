# Mot de passe oublié : jeton masqué dans les journaux Monolog

- **Date** : 2026-12-13 18:47
- **Branche** : feature_18_mot_de_passe_oublie

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | session de correction indépendante : processeur Monolog, tests, ADR et docs, fiche |

**Échecs et reprises** : 1) le test unitaire vérifiait le jeton avec `serialize()`, qui inclut les arguments de la trace PHP (l'exception d'origine), ce que Monolog ne fait jamais : vérification refaite avec le formateur JSON de la production, traces comprises. 2) l'écouteur de test qui simule la panne se déclenchait aussi sur la sous-requête du contrôleur d'erreur : limité à la requête principale. Contre-épreuve : processeur neutralisé, les 9 tests fonctionnels échouent (« Jeton complet. »).

## Fichier(s) modifié(s)

- `src/Log/ResetPasswordTokenProcessor.php` — créé
- `src/Log/MaskedException.php` — créé
- `tests/Log/ResetPasswordTokenProcessorTest.php` — créé
- `tests/Controller/ResetPasswordJournauxTest.php` — créé
- `docs/architecture/decisions/0008-reinitialisation-du-mot-de-passe.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `documentation-dev/2026-12-13_18-47_Mot-de-passe-oublie-jeton-hors-journaux-Monolog.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Processeur Monolog `#[AsMonologProcessor]` (tous canaux, tous environnements, appliqué avant les handlers, donc avant le tampon de `fingers_crossed`) : `route_parameters.token` → `***` pour `app_reset_password` (et `app_reset_password.{langue}`), segment du jeton → `***` dans message, contexte et `extra` pour les 4 chemins localisés ; exception contenant un jeton remplacée dans le journal par `MaskedException` (classe d'origine, message masqué, code, fichier, ligne, exceptions précédentes). Enregistrements sans jeton renvoyés inchangés.
- Vérifié en `APP_ENV=prod` (cache temporaire supprimé ensuite) : processeur tagué `monolog.processor` et ajouté (`pushProcessor`) au logger `request`.

## Raison

Résultat de revue de gravité élevée : le journal « Matched route » contenait le jeton complet (`route_parameters.token`, `request_uri`) et `fingers_crossed` le publie en production lors d'une erreur.

## Vérification

`verificateur` et suite complète non lancés, à la demande de l'utilisateur. Tests ciblés : `tests/Log`, `tests/Controller/ResetPasswordJournauxTest.php`, `ResetPasswordTest.php`, `ResetPasswordLimitesTest.php`, `tests/Service/Security` : OK (99 tests, 871 assertions). PHPStan : 0 erreur. PHP-CS-Fixer `--dry-run` : 0 sur 238 fichiers. `lint:container`, `lint:twig` (35), `lint:yaml` (36) : OK.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » mis à jour.

## Message de commit proposé

```
fix: masquer le jeton de réinitialisation dans les journaux Monolog (processeur, exceptions comprises)
```
