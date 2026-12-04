# Stack Docker de dev (étape 1)

- **Date** : 2026-12-01 15:17
- **Branche** : feature_03_devops_install_docker

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (claude-opus-5-5) | orchestration, rédaction de la fiche, mise à jour de la mémoire |
| devops | sonnet | création de `compose.yaml` et `docker/`, build et démarrage de la stack, contrôles — terminé |
| verificateur | haiku | contrôle de la stack (config, services, PHP, nginx, HTTP, PDO, secrets) — OK |

**Échecs et reprises** :
- `devops` : le chemin `/home/...` passé à `wsl.exe` depuis Git-Bash était converti (`ERROR_PATH_NOT_FOUND`) → repris avec `MSYS_NO_PATHCONV=1`.
- `devops` : premier `docker compose up` en échec (`docker-credential-desktop.exe: exec format error`, `credsStore` de `~/.docker/config.json` inutilisable depuis WSL) → contourné avec `DOCKER_CONFIG=/tmp/dockercfg` (`config.json` vide), sans modifier la configuration de l'utilisateur.

## Fichier(s) modifié(s)

- `compose.yaml` — créé
- `docker/php/Dockerfile` — créé
- `docker/php/dev.ini` — créé
- `docker/nginx/default.conf` — créé
- `JOURNAL.md` — modifié (fusion du contenu de `JOURNAL.MD`, à la demande de l'utilisateur)
- `JOURNAL.MD` — supprimé (doublon de casse ; `README.md` pointe vers `JOURNAL.md`)

## Résumé des changements

- `compose.yaml` (projet `instruments_ti`) : `nginx` 1.27-alpine (port 8000), `php` construit depuis `docker/php`, `database` MariaDB 11.4 (volume `database_data`, healthcheck, non exposée à l'hôte), `phpmyadmin` 5 (port 8080), `mailer` Mailpit (UI 8025, SMTP 1025), volume `composer_cache`.
- Image PHP `php:8.5-fpm` : extensions intl, pdo_mysql, gd, zip, opcache ; Composer 2 ; utilisateur `app` (UID/GID 1000 en build-arg, aligné sur `webdev`) ; `dev.ini` (mémoire, timezone, erreurs affichées, opcache).
- Nginx : racine `public/`, `/uploads/` servi directement, seul `index.php` transmis à php-fpm.
- `DATABASE_URL` et `MAILER_DSN` injectés dans `php` ; identifiants de dev par défaut surchargeables par variables d'environnement, aucun `.env` créé.

## Raison

Étape 1 de `PLAN.md` : disposer d'une stack de dev isolée (séparation nginx / php-fpm, sans Node, sans secret versionné, droits alignés sur l'utilisateur WSL) avant de générer le squelette Symfony.

## Vérification

Verdict de `verificateur` : **OK**. PHPUnit et lints Symfony sans objet (squelette absent).
- `docker compose config` valide ; 5 services up, `database` et `mailer` healthy.
- PHP 8.5.13, extensions présentes, Composer 2.11.3, utilisateur uid 1000 non root ; `nginx -t` OK.
- HTTP : 8000 → 404 (attendu), 8080 → 200, 8025 → 200 ; connexion PDO à MariaDB 11.4.13 OK.
- Aucun secret versionné.
- Non bloquant : tags non épinglés (`php-extension-installer:latest`, `composer:2`, `mailpit:latest`, `phpmyadmin:5`) à figer avant la CI ; identifiants de dev en clair dans `compose.yaml` (dev uniquement).

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise », « À faire », « Points ouverts ».

## Message de commit proposé

```
feat: ajouter la stack Docker de dev (nginx, php 8.5-fpm, MariaDB 11.4, phpMyAdmin, Mailpit)
```
