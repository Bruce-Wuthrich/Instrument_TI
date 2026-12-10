# Intégration continue (GitHub Actions)

> Source : `.github/workflows/ci.yml` (étape 13 de `PLAN.md`). La CI joue le rôle d'**environnement de préproduction automatisé** : installation propre, lints, migrations sur base éphémère, analyse statique, style, tests, puis construction des images de production. Le déploiement sur le VPS est décrit dans [`vps-preprod.md`](vps-preprod.md).

## 1. Déclenchement et garde-fous

- Déclenchée à chaque `push` (toutes branches) et à chaque `pull_request`.
- `permissions: contents: read` : le jeton du workflow ne peut que lire le dépôt.
- `concurrency` par branche avec `cancel-in-progress` : une nouvelle poussée annule l'exécution en cours de la même branche.
- Actions tierces **épinglées par SHA de commit** (avec la version en commentaire) : `actions/checkout`, `actions/cache`, `shivammathur/setup-php`. Pour monter de version : relever le SHA du nouveau tag (`gh api repos/<action>/commits/<tag> --jq .sha`), le remplacer et relire la page de version.
- `persist-credentials: false` au checkout : le jeton n'est pas laissé dans `.git`.
- Aucun secret GitHub n'est nécessaire : `APP_SECRET` et le mot de passe de la base sont des valeurs jetables écrites dans le workflow (base éphémère détruite en fin de job).

## 2. Job `qualite` (ubuntu-24.04, PHP 8.5, service MariaDB 11.4)

| # | Étape | Commande | Ce qu'elle garantit |
|---|-------|----------|---------------------|
| 1 | PHP | `shivammathur/setup-php` : `intl`, `pdo_mysql`, `gd`, `zip`, `opcache`… | Mêmes extensions que l'image Docker |
| 2 | Cache | `actions/cache` sur le cache de Composer (clé : `composer.lock`) | Installations plus rapides |
| 3 | Validation | `composer validate --strict` | `composer.json` / `composer.lock` cohérents |
| 4 | Installation | `composer install` | Dépendances au verrou ; les `auto-scripts` (`cache:clear`, `assets:install`, `importmap:install`) s'exécutent |
| 5 | Audit | `composer audit` | Aucune vulnérabilité connue dans les dépendances |
| 6 | Lints | `lint:container`, `lint:twig templates/`, `lint:yaml config/` | Services injectés correctement, gabarits et YAML valides |
| 6 bis | Traductions | `lint:translations`, puis `.github/scripts/check-translations.sh` | Catalogues fr / en / es / nl syntaxiquement valides et sans clé manquante (domaines `messages` et `validators`) ; le script exclut seulement `validation.admin.*` (back-office en français seul, ADR 0006) et passe par `debug:translation <locale> --only-missing --domain=<domaine>` (code 65 filtré). Les clés EasyAdmin du vendor ne sont pas contrôlées (domaine hors liste) |
| 7 | Workflow | `workflow:dump order_process` (+ contrôle `digraph`) | Le workflow est valide et affichable |
| 8 | Migrations | `doctrine:migrations:migrate -n --env=test` | **Les migrations s'appliquent sur une base vide** (exigence du cahier des charges) |
| 9 | Schéma | `doctrine:schema:validate --env=test` | Le schéma migré correspond au mapping des entités (aucune migration oubliée) |
| 10 | Cache dev | `cache:warmup --env=dev` | Prérequis de PHPStan (`var/cache/dev/App_KernelDevDebugContainer.xml`) |
| 11 | PHPStan | `vendor/bin/phpstan analyse` (niveau 6) | Analyse statique de `src/` et `tests/` |
| 12 | Style | `vendor/bin/php-cs-fixer fix --dry-run --diff` | Règles `@Symfony` respectées ; le job échoue sans rien modifier |
| 13 | Tests | `php bin/phpunit` | Suite complète (panier, commande, paiement, stock, back-office…) |

Particularités de la base de test : le service MariaDB crée la base `app_test` ; `DATABASE_URL` pointe sur `app` et Doctrine ajoute le suffixe `_test` en environnement `test` (`dbname_suffix` de `doctrine.yaml`). `tests/bootstrap.php` force `APP_ENV=test`, donc PHPUnit utilise aussi `app_test` ; Foundry (`ResetDatabase`) la réinitialise avant les tests. Les emails de test ne partent nulle part (`config/packages/test/mailer.yaml`).

## 3. Job `images-prod`

Construit les images de production (`docker/Dockerfile.prod`, cibles `php` et `nginx`) :

- `composer install --no-dev --classmap-authoritative`, `asset-map:compile`, `cache:warmup` en `APP_ENV=prod` : **le build échoue si le code de production dépend d'un paquet de dev** (factories Foundry, fixtures…) ;
- `nginx -t` valide `docker/nginx/prod.conf` ;
- contrôle que l'image PHP n'active ni `display_errors` ni `expose_php` ;
- `docker compose -f compose.prod.yaml config` valide le fichier Compose de prod avec des variables factices ; un second contrôle valide `compose.prod.yaml` + `compose.demo.yaml` (`DEMO_PASSWORD` factice) ;
- l'image `php` d'exécution est construite sans `git`, `unzip` ni Composer (présents seulement dans les étapes `build` et `demo`), avec le code en `root:root` : la CI vérifie que `git` et `composer` sont absents de l'image et que `www-data` ne peut pas écrire dans `src/`.

Les images ne sont ni publiées ni déployées par la CI.

## 4. Lire un échec

1. Ouvrir l'onglet **Actions** du dépôt (ou la coche rouge sur le commit / la pull request), puis le job en échec : la première étape rouge indique la cause ; ouvrir son journal.
2. Reproduire en local dans le conteneur `php` (la CI exécute les mêmes commandes) :

| Étape rouge | Reproduction locale |
|-------------|---------------------|
| Lints | `docker compose exec php php bin/console lint:container` (puis `lint:twig templates/`, `lint:yaml config/`) |
| Traductions | `docker compose exec php php bin/console lint:translations` puis `docker compose exec php .github/scripts/check-translations.sh` (affiche les clés manquantes par langue et domaine) |
| Migrations / Schéma | `docker compose exec php php bin/console doctrine:migrations:migrate -n --env=test` puis `doctrine:schema:validate --env=test` (ou `make:migration` si le schéma diverge) |
| PHPStan | `docker compose exec php php bin/console cache:warmup` puis `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` |
| PHP-CS-Fixer | `docker compose exec php vendor/bin/php-cs-fixer fix --diff` (applique les corrections), puis recommitter |
| PHPUnit | `docker compose exec php php bin/phpunit --filter NomDuTest` |
| `composer audit` | `docker compose exec php composer audit` ; mettre à jour le paquet concerné |
| `images-prod` | `docker build -f docker/Dockerfile.prod --target php .` ; lire l'erreur de `cache:warmup` ou de `composer install --no-dev` |

3. Une étape verte en local mais rouge en CI vient presque toujours de : `composer.lock` non committé, fichier ignoré par Git (donc absent de la CI), base non vide en local, ou dépendance au réseau (`importmap:install` télécharge des bibliothèques JS).
4. Relancer uniquement les jobs en échec : **Re-run failed jobs**.

## 5. Badge du README

À ajouter en tête de `README.md` (remplacer le propriétaire / dépôt si nécessaire) :

```markdown
[![CI](https://github.com/Bruce-Wuthrich/Instrument_TI/actions/workflows/ci.yml/badge.svg)](https://github.com/Bruce-Wuthrich/Instrument_TI/actions/workflows/ci.yml)
```

Le badge reflète la dernière exécution de la branche par défaut. Pour une branche précise : ajouter `?branch=feature_14_ci_github` à l'URL de l'image.

## 6. Branches protégées (recommandé)

Dans *Settings > Branches*, protéger `main` : exiger les contrôles `Lints, migrations, analyse et tests` et `Images de production` avant fusion, et une pull request relue. Voir les exigences du cahier des charges (historique de branches et pull requests).

## 7. Ce qui n'a pas pu être vérifié sans GitHub

Le workflow n'a pas été exécuté sur GitHub Actions (aucune poussée). Vérifié en local : syntaxe YAML, chaque commande rejouée dans le conteneur `php` (sur une base de test vierge), construction des images de production. À constater au premier `push` : disponibilité de PHP 8.5 dans `setup-php`, durée du job, accès réseau de `importmap:install`, et comportement du service MariaDB (délai de démarrage couvert par l'étape « Attente de la base »).
