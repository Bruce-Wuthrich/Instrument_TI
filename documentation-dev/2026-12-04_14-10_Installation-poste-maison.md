# Installation du projet sur le poste de la maison

- **Date** : 2026-12-04 14:10
- **Branche** : feature_09_inscription

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | comparaison clone / poste de l'école, démarrage de la stack, `composer install`, `.env.local`, migrations, fixtures, base `app_test`, hook rendu portable, rédaction de la fiche |
| verificateur | haiku | lint conteneur / Twig / YAML OK, 70 tests / 703 assertions OK, `/` et `/catalogue` en HTTP 200 — verdict OK |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `.claude/hooks/docker-up.sh` — modifié
- `.claude/settings.local.json` — créé (non versionné)
- `.env.local` — créé (non versionné)
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-04_14-10_Installation-poste-maison.md` — créé

## Résumé des changements

- Clone de `feature_09_inscription` (`3bf8b79`) dans `/home/bruce/Instrument_TI` : code identique au poste de l'école, étape 7 bien committée.
- Stack Docker construite et démarrée (contournement `DOCKER_CONFIG=/tmp/dockercfg`, `credsStore: desktop.exe` présent ici aussi).
- `composer install` dans le conteneur php ; `.env.local` créé avec un `APP_SECRET` aléatoire propre à ce poste.
- Migrations appliquées, fixtures chargées (91 images régénérées dans `public/uploads/products/`), base `app_test` créée avec `GRANT` à `app`.
- `docker-up.sh` : racine du dépôt déduite de l'emplacement du script au lieu du chemin de l'école codé en dur ; le relais Windows → WSL utilise `INSTRUMENTS_TI_WSL_PATH` (défaut : `/home/webdev/instruments_TI`).
- Hook SessionStart déclaré dans `.claude/settings.local.json` (non versionné, comme à l'école).

## Raison

Travailler à la maison avec un environnement identique à celui de l'école ; un clone Git ne transporte ni dépendances, ni base, ni images, ni secrets, ni réglages locaux de Claude Code.

## Vérification

Verdict de `verificateur` : OK (70 tests verts, linters OK, pages publiques en 200).

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » mis à jour (étape 7 committée, poste de la maison, hook portable).

## Message de commit proposé

```
chore: hook de démarrage Docker indépendant du chemin du dépôt
```
