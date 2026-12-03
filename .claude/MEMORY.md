# Mémoire du projet

Mémoire partagée et versionnée : décisions, préférences, points ouverts. À mettre à jour à la fin de chaque tâche significative.

## Point de reprise

- **2026-12-03 10:31** — Branche `feature_05_install_bundle`. Étapes 1 à 3 committées (dernier commit `1c5bdf8`). Décision : entité catégorie retenue (voir « Décisions »). Fiche : `documentation-dev/2026-12-03_10-31_Decision-categories-produits.md`. Aucune entité, aucun test. Composer : `docker compose exec -e COMPOSER_CACHE_DIR=/tmp/composer-cache php composer ...` tant que le volume reste à root. Prochaine étape : étape 4 (modèle de données — `architecte`).
- **Astuces d'exécution** : depuis Git-Bash, préfixer `MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/instruments_TI bash -c '...'`. Tant que `~/.docker/config.json` contient `"credsStore": "desktop.exe"`, exporter `DOCKER_CONFIG=/tmp/dockercfg` (avec `config.json` = `{}`) avant `docker compose`.

## À faire

- [x] Créer la stack Docker de dev (`compose.yaml` : `nginx`, `php` 8.5-fpm, `database` MariaDB 11.4, `phpmyadmin`, `mailer` Mailpit) — agent `devops` (2026-12-01)
- [ ] Épingler les tags d'images non figés (`php-extension-installer:latest`, `composer:2`, `mailpit:latest`, `phpmyadmin:5`) avant la CI
- [x] Générer le squelette Symfony 7.4 LTS `--webapp` — agent `dev-symfony` (2026-12-01)
- [ ] Rendre le volume `composer_cache` inscriptible par l'utilisateur `app` (actuellement root) — agent `devops`
- [ ] Régénérer `APP_SECRET` dans `.env.local` (l'ancien a fuité dans `.env.dev` du commit `c855a1a`) et committer la suppression de `.env.dev`
- [x] Installer les bundles de la stack (Vich, Liip, EasyAdmin 5, Symfony UX, fixtures + Foundry) — agent `dev-symfony` (2026-12-03)
- [ ] Rédiger `docs/devops/docker-setup.md` et `docs/architecture/overview.md` — agent `redacteur-docs`
- [ ] Mettre en place la CI GitHub Actions (préproduction)

## Décisions

- Fixtures de démo : `doctrine/doctrine-fixtures-bundle` + `zenstruck/foundry` (2026-11-26).
- Poste de dev : PHP 8.4 minimum, Composer et Symfony CLI aussi installés dans WSL pour l'outillage local ; le projet s'exécute toujours dans Docker (commandes via `docker compose exec php`, pas de `symfony serve`) (2026-11-27).
- Traçabilité : la session principale (jamais un sous-agent) rédige une fiche `documentation-dev/` par action ou enchaînement, selon `_modele.md`, à partir des comptes rendus « Fin de mission » normalisés des agents ; `redacteur-docs` se limite à `docs/` et `README.md` (2026-11-30).
- Famille d'instruments : **violons et violoncelles** (source : `README.md`, reporté le 2026-12-01).
- Public cible : **passionnés de musique et collectionneurs d'instruments rares** ; vente de matériel pour violon et violoncelle (source : `README.md`, reporté le 2026-12-01).
- Langues de la future traduction : **anglais, espagnol, néerlandais** (source : `README.md`, reporté le 2026-12-01).
- Catégories de produits : **oui, une entité catégorie** avec plusieurs catégories de vente (violon, violoncelle, instruments, accessoires, etc.). Structure (liste plate, hiérarchie, ou deux axes famille × type de produit) et liste exacte à concevoir par `architecte` à l'étape 4 puis à faire valider par l'utilisateur (2026-12-03).
- LiipImagine : driver `gd` (Imagick non installé) (2026-12-03).
- Mise à jour auto : à chaque session, `docker compose up -d --build --pull always` via hook SessionStart ; pas de `composer update` automatique ni de Dependabot (2026-12-03).

## Points ouverts

- `~/.docker/config.json` (WSL) : retirer `credsStore: desktop.exe` durablement ou garder le contournement `DOCKER_CONFIG` — à décider par l'utilisateur.
- `JOURNAL.MD` et `JOURNAL.md` coexistent à nouveau (l'éditeur de l'utilisateur écrit dans `JOURNAL.MD` ; `README.md` pointe vers `JOURNAL.md`) : l'utilisateur choisit le nom à garder — Claude n'y touche pas.
