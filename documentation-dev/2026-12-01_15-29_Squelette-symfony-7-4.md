# Squelette Symfony 7.4 LTS webapp (étape 2)

- **Date** : 2026-12-01 15:29
- **Branche** : feature_04_install_symfony

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (claude-opus-5-5) | orchestration, rédaction de la fiche, mise à jour de la mémoire |
| dev-symfony | sonnet | génération du squelette 7.4 + `composer require webapp` dans le conteneur `php`, configuration `.env` — terminé |
| verificateur | haiku | lints, PHPUnit, `about`, connexion BDD, Mailpit, HTTP, secrets, infrastructure — OK |

**Échecs et reprises** :
- `dev-symfony` : cache Composer `/home/app/.composer/cache` non inscriptible (volume `composer_cache` possédé par root, hérité de l'étape 1) → contourné avec `COMPOSER_CACHE_DIR=/tmp/cc`, correctif Docker laissé en point ouvert.
- `dev-symfony` : `create-project --no-scripts` dans `/tmp/sf` ne produisait que `composer.json` → fichier copié dans le projet (`cp -n`), recettes appliquées par `composer install` dans le dépôt.
- `dev-symfony` : la recette a écrit un `APP_SECRET` généré dans `.env.dev` (committable) → secret déplacé dans `.env.local` (ignoré), `.env.dev` supprimé.
- Commit utilisateur `c855a1a` effectué pendant l'installation : il contient un état partiel, dont `.env.dev` avec le secret de dev. Suppression à enregistrer au prochain commit ; secret à régénérer dans `.env.local`.

## Fichier(s) modifié(s)

- `composer.json` — créé (commit `c855a1a`), puis modifié
- `composer.lock` — créé (commit `c855a1a`), puis modifié
- `symfony.lock` — créé (commit `c855a1a`), puis modifié
- `.env` — créé (commit `c855a1a`), puis modifié
- `.env.dev` — supprimé
- `.env.test` — créé
- `.env.local` — créé (ignoré par Git, contient `APP_SECRET`)
- `.gitignore` — modifié (blocs Flex ajoutés, aucune ligne retirée)
- `.editorconfig` — créé
- `bin/console` — créé
- `bin/phpunit` — créé
- `config/bundles.php` — créé, puis modifié
- `config/reference.php` — créé, puis modifié
- `config/packages/` — créé (cache, framework, routing, asset_mapper, csrf, debug, doctrine, doctrine_migrations, mailer, messenger, monolog, notifier, property_info, security, translation, twig, ux_turbo, validator, web_profiler)
- `config/routes/` — créé (framework, security, web_profiler)
- `config/routes.yaml` — créé
- `config/services.yaml` — créé
- `config/preload.php` — créé
- `public/index.php` — créé
- `src/Kernel.php` — créé
- `src/Controller/`, `src/Entity/`, `src/Repository/` — créés (vides)
- `templates/` — créé
- `translations/` — créé
- `migrations/` — créé
- `tests/` — créé
- `assets/` — créé
- `importmap.php` — créé
- `phpunit.dist.xml` — créé

## Résumé des changements

- Squelette `symfony/skeleton` 7.4.* puis `composer require webapp` (Twig, Doctrine ORM + migrations, Security, Mailer, Messenger, AssetMapper, ux-turbo, stimulus-bundle, PHPUnit, profiler).
- `composer.json` : PHP `>=8.4`, `extra.symfony.require` = `7.4.*`, `extra.symfony.docker` = `false` (recettes Docker désactivées : `compose.yaml` intact, pas de `compose.override.yaml`).
- `.env` : `DATABASE_URL` MariaDB 11.4 aligné sur `compose.yaml`, `MAILER_DSN=smtp://mailer:1025`, `APP_SECRET` vide.

## Raison

Étape 2 de `PLAN.md` : disposer du socle Symfony 7.4 LTS fonctionnel dans la stack Docker, sans secret versionné et sans toucher à l'infrastructure, avant l'installation des bundles (étape 3).

## Vérification

Verdict de `verificateur` : **OK**.
- `lint:container`, `lint:twig templates/` (1 fichier), `lint:yaml config/` (24 fichiers) : OK.
- `bin/phpunit` : PHPUnit 13.4.8, « No tests executed! » (attendu, aucun test).
- `about` : Symfony 7.4.25 LTS, PHP 8.5.13, env `dev`.
- `dbal:run-sql "SELECT 1"` : OK ; `MAILER_DSN` = `smtp://mailer:1025`.
- `localhost:8000` : 404 « Welcome to Symfony! » (attendu sans route).
- `compose.yaml` et `docker/` inchangés.
- Non bloquant : `.env.test` contient l'`APP_SECRET` de test standard de la recette Symfony (`$ecretf0rt3st`), valeur conventionnelle destinée à être versionnée.

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise », « À faire », « Points ouverts ».

## Message de commit proposé

```
feat: installer le squelette Symfony 7.4 LTS (webapp) configuré pour MariaDB et Mailpit
```
