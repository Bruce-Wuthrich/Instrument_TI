# Hook de démarrage et de mise à jour automatique de la stack Docker

- **Date** : 2026-12-03 10:05
- **Branche** : feature_04_install_symfony

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Relance de la stack (`docker compose up -d`), création du script et du hook SessionStart, test manuel, rédaction de la fiche |

**Échecs et reprises** : `jq` absent de WSL, validation du JSON faite avec Python.

## Fichier(s) modifié(s)

- `.claude/hooks/docker-up.sh` — créé
- `.claude/settings.local.json` — modifié (non versionné)
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Script `.claude/hooks/docker-up.sh` : `docker compose up -d --build --pull always --quiet-pull`, avec le contournement `DOCKER_CONFIG=/tmp/dockercfg`. Côté Windows (Git-Bash), il se relance dans WSL. Journal complet : `/tmp/instruments_ti-docker-up.log`. Il affiche ensuite l'état des services, ou les 15 dernières lignes du journal en cas d'échec.
- Hook `SessionStart` (matcher `startup`, timeout 600 s) dans `.claude/settings.local.json` : il lance le script à chaque ouverture de session Claude Code.

## Raison

Demande de l'utilisateur : garder automatiquement la stack Docker lancée et à jour (images Docker et PHP). Option retenue : démarrage automatique avec rafraîchissement des images. Dependabot et `composer update` automatique ont été écartés. Les images suivent les tags fixés par `compose.yaml` : une fois ces tags épinglés (voir « À faire »), seuls les correctifs du même tag seront récupérés.

## Vérification

Sans objet (aucun code applicatif modifié). Test manuel du script : OK en 1 min 18 (nouvelles images MariaDB et Mailpit téléchargées, les 5 services démarrés).

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise » et « Décisions ».

## Message de commit proposé

```
chore: hook de démarrage et de mise à jour automatique de la stack Docker
```
