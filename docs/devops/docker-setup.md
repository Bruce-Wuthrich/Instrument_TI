# Stack Docker de développement

> Document de référence (étape 12 de `PLAN.md`). Source : `compose.yaml`, `docker/`, `.claude/hooks/docker-up.sh`. L'architecture applicative est décrite dans [`../architecture/overview.md`](../architecture/overview.md).

En développement, toutes les briques tournent dans des conteneurs. Les commandes PHP, Composer et Symfony s'exécutent **dans le conteneur `php`** (`docker compose exec php ...`). Le projet s'appelle `instruments_ti` (`name:` de `compose.yaml`).

## 1. Services

| Service | Image | Rôle | Ports publiés | Volumes |
|---------|-------|------|---------------|---------|
| `nginx` | `nginx:1.27-alpine` | Serveur HTTP, sert `public/`, relaie les `.php` à `php:9000` | `127.0.0.1:8000:80` | `.` → `/var/www/html` (lecture seule) ; `docker/nginx/default.conf` |
| `php` | build `docker/php` (`php:8.5-fpm`) | PHP-FPM, Composer, console Symfony | aucun (`9000` interne seulement) | `.` → `/var/www/html` ; volume `composer_cache` |
| `database` | `mariadb:11.4` | Base de données | aucun | volume `database_data` ; healthcheck `healthcheck.sh --connect --innodb_initialized` |
| `phpmyadmin` | `phpmyadmin:5.2.3` | Interface d'administration SQL (dev) | `127.0.0.1:8080:80` | aucun |
| `mailer` | `axllent/mailpit:v1.34.1` | Capture des e-mails (SMTP et interface web) | `127.0.0.1:8025:8025` (web), `127.0.0.1:1025:1025` (SMTP) | aucun |

Points communs :
- Tous les ports publiés sont liés à `127.0.0.1` : rien n'est exposé sur le réseau local.
- `php` dépend de `database` (condition `service_healthy`) ; `nginx` dépend de `php` ; `phpmyadmin` dépend de `database`.
- `restart: unless-stopped` sur chaque service.

### 1.1 Variables d'environnement injectées

`compose.yaml` injecte dans le conteneur `php` :

| Variable | Valeur (défaut) | Remarque |
|----------|-----------------|----------|
| `APP_ENV` | **non défini** | Symfony lit `APP_ENV=dev` dans `.env` ; un `-e APP_ENV=...` explicite est pris en compte (voir section 7) |
| `DATABASE_URL` | `mysql://app:app@database:3306/app?serverVersion=11.4.0-MariaDB&charset=utf8mb4` | Surchargeable par `MARIADB_USER`, `MARIADB_PASSWORD`, `MARIADB_DATABASE` |
| `MAILER_DSN` | `smtp://mailer:1025` | Mailpit |

`database` reçoit `MARIADB_DATABASE` (défaut `app`), `MARIADB_USER` (`app`), `MARIADB_PASSWORD` (`app`), `MARIADB_ROOT_PASSWORD` (`root`). Ce sont des identifiants de **développement non sensibles** ; ne jamais les réutiliser hors dev.

`phpmyadmin` se connecte automatiquement à `database` avec `PMA_USER` / `PMA_PASSWORD` (mêmes valeurs que l'application). phpMyAdmin et Mailpit sont **réservés au dev** : ne pas les déployer en préproduction.

Remarque : `docker compose` lit aussi le fichier `.env` de Symfony pour l'interpolation (`${VAR}`) ; il ne contient aucune variable utilisée par `compose.yaml` en dehors des défauts.

Les fichiers `.env` committés contiennent les mêmes valeurs de dev (`DATABASE_URL`, `MAILER_DSN`). `APP_SECRET` est dans `.env.local`, non versionné.

## 2. Dossier `docker/`

### 2.1 `docker/php/` — image PHP

- `Dockerfile` : `FROM php:8.5-fpm`, paquets système `git` et `unzip`, `install-php-extensions intl pdo_mysql gd zip opcache`, Composer copié depuis `composer:2.11.3` ; `install-php-extensions` depuis `ghcr.io/mlocati/php-extension-installer:2.13.4` (versions épinglées : les changer volontairement) ; `/home/app/.composer` appartient à `app` (un volume `composer_cache` neuf en hérite).
- Pas de Node.js : les assets passent par AssetMapper.
- Utilisateur `app` créé avec les UID/GID passés en `build args` (défaut `1000`, compose les lit depuis `UID` et `GID`), pour que les fichiers créés dans le dépôt appartiennent à l'utilisateur WSL. PHP-FPM tourne sous `app` (`USER app`).
- `dev.ini` est copié dans `conf.d/zz-dev.ini` : `memory_limit = 512M`, `display_errors = On`, `error_reporting = E_ALL`, `date.timezone = Europe/Paris`, `upload_max_filesize = 8M`, `post_max_size = 10M`, OPcache avec `validate_timestamps = 1`.
- Ce fichier est **de dev** : il ne doit pas être repris en préproduction (CLAUDE.md, audit F2).

### 2.2 `docker/nginx/default.conf`

- `root /var/www/html/public` ; front contrôleur `index.php` relayé à `php:9000` (FastCGI, `internal`).
- `/uploads/` servi directement par nginx (`try_files`, `expires 1h`, pas de log d'accès) : images produit et miniatures.
- Tout autre fichier `.php` renvoie 404.
- `client_max_body_size 10M`.
- En-têtes au niveau `server` uniquement : `X-Frame-Options DENY`, `X-Content-Type-Options nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy` (appliquée) et `Content-Security-Policy-Report-Only` (à durcir avec des nonces). **Pas de HSTS** en HTTP local.

## 3. Démarrage

```bash
cd /home/webdev/instruments_TI          # racine du dépôt, dans WSL
docker compose up -d --build            # construit l'image php si besoin et démarre les 5 services
docker compose ps                       # état : database doit être « healthy »
docker compose logs -f php              # suivre un service (nginx, php, database, mailer, phpmyadmin)
docker compose down                     # arrêter et supprimer les conteneurs (volumes conservés)
docker compose build php                # reconstruire seulement l'image php
```

Accès :

| Interface | URL | Usage |
|-----------|-----|-------|
| Site Symfony (nginx) | http://localhost:8000 | Front et `/admin` |
| phpMyAdmin | http://localhost:8080 | Consultation SQL (dev) |
| Mailpit | http://localhost:8025 | E-mails capturés (confirmation de commande) |

## 4. Hook de démarrage de session (`.claude/hooks/docker-up.sh`)

Le hook `SessionStart` de Claude Code lance `bash "$CLAUDE_PROJECT_DIR/.claude/hooks/docker-up.sh"` (délai 600 s). Il :
1. détecte la racine du dépôt à partir de son propre emplacement ;
2. si `docker` est absent (poste Windows, Git-Bash), relance le script dans WSL via `wsl.exe -d Ubuntu-22.04 --cd <chemin>` (chemin surchargeable par `INSTRUMENTS_TI_WSL_PATH`, défaut `/home/webdev/instruments_TI`) ;
3. contourne le `credsStore` `desktop.exe` en exportant `DOCKER_CONFIG=/tmp/dockercfg` (fichier `config.json` = `{}`) ;
4. exécute `docker compose up -d --build --pull always --quiet-pull`, journal dans `/tmp/instruments_ti-docker-up.log` (côté WSL) ;
5. affiche l'état des services, ou les 15 dernières lignes du journal en cas d'échec. Il sort toujours avec le code 0 (il n'interrompt pas la session).

Les images sont donc rafraîchies à chaque session (pas de `composer update` automatique, voir `.claude/MEMORY.md`).

La déclaration du hook est dans `.claude/settings.local.json`, **non versionné** (ignoré par `.gitignore`) : à recréer sur chaque poste.

## 5. Commandes courantes

Toutes les commandes s'exécutent depuis la racine du dépôt.

### Composer

```bash
docker compose exec php composer install
docker compose exec php composer require <paquet>
# Tant que le volume composer_cache appartient à root (voir section 6) :
docker compose exec -e COMPOSER_CACHE_DIR=/tmp/composer-cache php composer require <paquet>
```

### Console Symfony, base et données

```bash
docker compose exec php php bin/console cache:clear
docker compose exec php php bin/console make:migration
docker compose exec php php bin/console doctrine:migrations:migrate -n
docker compose exec php php bin/console doctrine:migrations:status
docker compose exec php php bin/console doctrine:fixtures:load -n     # DEV : vide la base et public/uploads/products/
docker compose exec php php bin/console workflow:dump order_process   # graphe DOT du workflow
docker compose exec php php bin/console debug:config framework workflows
```

Ne jamais utiliser `doctrine:schema:update --force` (CLAUDE.md §2.2) : les changements passent par les migrations.

### Lints

```bash
docker compose exec php php bin/console lint:container
docker compose exec php php bin/console lint:twig templates/
docker compose exec php php bin/console lint:yaml config/
```

### Tests

```bash
docker compose exec php php bin/phpunit
docker compose exec php php bin/phpunit tests/Workflow/OrderWorkflowTest.php
docker compose exec php php bin/phpunit --filter nomDeLaMethode
```

Le fichier `bin/phpunit` n'est pas exécutable : il faut passer par `php bin/phpunit`. Ne pas lancer deux suites en parallèle (base `app_test` partagée).

## 6. Base de test `app_test`

- Les tests utilisent la base `app_test` : `doctrine.yaml` ajoute le suffixe `_test` à `DATABASE_URL` dans l'environnement `test`.
- La base est créée par `docker/mariadb/init/01-base-de-test.sql` (`CREATE DATABASE app_test` + `GRANT` à `app`), monté dans `/docker-entrypoint-initdb.d`. **MariaDB n'exécute ces scripts qu'à la première initialisation du volume `database_data`.** Sur un volume existant, l'appliquer à la main (non destructif) :

```bash
docker compose exec -T database mariadb -uroot -proot < docker/mariadb/init/01-base-de-test.sql
```

- Vérification : `docker compose exec database mariadb -uapp -papp -e "SHOW DATABASES; SHOW GRANTS;"`.

Le schéma de test se crée avec les migrations, par exemple : `docker compose exec -e APP_ENV=test php php bin/console doctrine:migrations:migrate -n`.

## 7. Contournements connus

| Sujet | Problème | Contournement actuel | Correction prévue |
|-------|----------|----------------------|-------------------|
| `APP_ENV` | `compose.yaml` forçait `APP_ENV=dev` (corrigé : variable retirée) | `tests/bootstrap.php` force toujours `APP_ENV=test` avant le kernel (Foundry viderait sinon la base de dev) : à conserver | — |
| `composer_cache` | Un volume créé avant le correctif du Dockerfile appartient à root | Une fois : `docker compose run --rm --user root php chown -R app:app /home/app/.composer` (non destructif) ; ou `docker compose down` puis `docker volume rm instruments_ti_composer_cache` (supprime seulement le cache) | Volume neuf : propriétaire `app` d'office |
| Docker Desktop (Windows) | `~/.docker/config.json` contient `"credsStore": "desktop.exe"`, inutilisable depuis WSL sans Docker Desktop | `export DOCKER_CONFIG=/tmp/dockercfg` (`config.json` = `{}`) ; le hook le fait automatiquement | Retirer `credsStore` ou garder le contournement (choix de l'utilisateur) |
| Git-Bash | Le chemin Linux est transformé par MSYS | `MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/instruments_TI bash -c '...'` | — |
| Images de base | `php:8.5-fpm`, `mariadb:11.4`, `nginx:1.27-alpine` restent sur un tag de branche (correctifs de sécurité par `--pull always`) ; `composer`, `php-extension-installer`, `mailpit` et `phpmyadmin` sont épinglés | Mise à jour volontaire des versions | — |

### 7.1 Remettre en `app` un volume `composer_cache` existant (commande non destructive)

Symptôme : `composer` échoue avec une erreur de permission sur `/home/app/.composer` (volume créé avant le correctif du Dockerfile, donc propriétaire `root`). Sur un poste qui a déjà ce volume (cas du second poste de l'utilisateur), sans rien supprimer :

```bash
docker compose run --rm --user root php chown -R app:app /home/app/.composer
```

Cette commande ne change que le propriétaire des fichiers du cache : le contenu du volume, la base et les uploads ne sont pas touchés (pas de `down -v`). Vérification : `docker compose exec php sh -c 'ls -ld /home/app/.composer && composer --version'` (propriétaire `app`), puis `docker compose exec php composer install` sans option `COMPOSER_CACHE_DIR`. Un volume créé après le correctif est déjà au nom de `app` : rien à faire.

## 8. Dépannage

| Symptôme | Cause probable | Action |
|----------|----------------|--------|
| `Cannot connect to the Docker daemon` | Docker Desktop arrêté (Windows) ou service Docker absent (WSL) | Démarrer Docker Desktop ; vérifier l'intégration WSL |
| `docker: command not found` depuis Git-Bash | Pas de Docker côté Windows | Passer par `wsl.exe` (le hook le fait) |
| `php` reste `starting`, `nginx` renvoie 502 | `database` pas encore `healthy` (démarrage MariaDB, `start_period` 30 s) | `docker compose ps`, puis `docker compose logs database` |
| `port is already allocated` sur 8000, 8025, 8080 ou 1025 | Un autre programme écoute déjà sur `127.0.0.1` | Arrêter le programme concerné ou modifier le port dans `compose.yaml` |
| `Access denied for user 'app'` pendant les tests | Base `app_test` absente ou sans droits | Section 6 |
| `composer` : erreur de permission sur `/home/app/.composer` | Volume `composer_cache` en root | Section 7 |
| Cache Symfony obsolète après modification de configuration | Cache de `var/cache` | `docker compose exec php php bin/console cache:clear` |
| Échec de `docker compose up` au démarrage de session | Erreur remontée par le hook | Consulter `/tmp/instruments_ti-docker-up.log` (côté WSL) |
| Le hook ne s'exécute pas sur un poste | Déclaration `SessionStart` absente (`settings.local.json` non versionné) | Recréer la déclaration sur le poste |

## 9. Comptes de démonstration (DEV uniquement)

Chargés par `doctrine:fixtures:load -n`, mot de passe `password` :

| Compte | Email | Rôle |
|--------|-------|------|
| Administrateur | `admin@instruments.test` | `ROLE_ADMIN` |
| Client | `client@instruments.test` | `ROLE_USER` |

Ces comptes sont réservés au développement : en préproduction, ils ne se chargent qu'avec un mot de passe choisi (`DEMO_PASSWORD`, voir [`vps-preprod.md`](vps-preprod.md) §9), jamais `password`.

## 10. Préproduction

Ce fichier ne décrit que la stack de développement. La préproduction a sa propre stack (`compose.prod.yaml`, `compose.demo.yaml` pour les fixtures de démo, `docker/Dockerfile.prod`, Caddy, nginx de prod, worker, Mailpit privé, sans phpMyAdmin) : voir [`vps-preprod.md`](vps-preprod.md). La CI est décrite dans [`github-actions.md`](github-actions.md).
