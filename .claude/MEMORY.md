# Mémoire du projet

Mémoire partagée et versionnée : décisions, préférences, points ouverts. À mettre à jour à la fin de chaque tâche significative.

## Point de reprise

- **2026-12-03 11:41** — Branche `feature_08_catalogue`. Étapes 1 à 5 committées. Étape 6 (catalogue public : `/`, `/catalogue`, `/catalogue/{slug}`, `/produit/{uuid}`, miniatures Liip `product_thumb` / `product_large`) faite, `verificateur` OK, **à committer**. Fiche : `documentation-dev/2026-12-03_11-41_Catalogue-public-etape-6.md`. 48 tests PHPUnit (base `app_test`). Textes en français en dur dans les templates (pas encore de `|trans`). Composer : `docker compose exec -e COMPOSER_CACHE_DIR=/tmp/composer-cache php composer ...` tant que le volume reste à root. Prochaine étape : étape 7 (authentification), suivie d'un passage `auditeur-securite`.
- **Astuces d'exécution** : depuis Git-Bash, préfixer `MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/instruments_TI bash -c '...'`. Tant que `~/.docker/config.json` contient `"credsStore": "desktop.exe"`, exporter `DOCKER_CONFIG=/tmp/dockercfg` (avec `config.json` = `{}`) avant `docker compose`.

## À faire

- [x] Créer la stack Docker de dev (`compose.yaml` : `nginx`, `php` 8.5-fpm, `database` MariaDB 11.4, `phpmyadmin`, `mailer` Mailpit) — agent `devops` (2026-12-01)
- [ ] Épingler les tags d'images non figés (`php-extension-installer:latest`, `composer:2`, `mailpit:latest`, `phpmyadmin:5`) avant la CI
- [x] Générer le squelette Symfony 7.4 LTS `--webapp` — agent `dev-symfony` (2026-12-01)
- [ ] Rendre le volume `composer_cache` inscriptible par l'utilisateur `app` (actuellement root) — agent `devops`
- [ ] Régénérer `APP_SECRET` dans `.env.local` (l'ancien a fuité dans `.env.dev` du commit `c855a1a`) et committer la suppression de `.env.dev`
- [x] Installer les bundles de la stack (Vich, Liip, EasyAdmin 5, Symfony UX, fixtures + Foundry) — agent `dev-symfony` (2026-12-03)
- [ ] Mettre à jour CLAUDE.md §4.1 : `imageFilename` est sur `ProductImage` (ADR 0003), plus sur `Product` — accord de l'utilisateur demandé
- [x] Vérifier à l'exécution que Vich renseigne `ProductImage.imageFilename` avant l'INSERT — OK aux fixtures (2026-12-03)
- [ ] Rendre la base de test reproductible : script d'init MariaDB (`CREATE DATABASE app_test` + `GRANT` à `app`), aujourd'hui créée à la main en root — agent `devops`
- [ ] `compose.yaml` force `APP_ENV=dev` dans le conteneur php : contourné dans `tests/bootstrap.php` (force `APP_ENV=test`) ; à revoir côté Docker — agent `devops`
- [x] Dépréciations LiipImagine : `twig.mode: lazy` (2026-12-03)
- [ ] Extraire les textes des templates vers des clés de traduction (`|trans`) avant d'ajouter EN / ES / NL
- [ ] Accessibilité du menu de catégories (sous-menus au survol en CSS seul, sans accès clavier ni tactile)
- [ ] Rédiger `docs/devops/docker-setup.md` et `docs/architecture/overview.md` — agent `redacteur-docs`
- [ ] Mettre en place la CI GitHub Actions (préproduction)

## Décisions

- Fixtures de démo : `doctrine/doctrine-fixtures-bundle` + `zenstruck/foundry` (2026-11-26).
- Poste de dev : PHP 8.4 minimum, Composer et Symfony CLI aussi installés dans WSL pour l'outillage local ; le projet s'exécute toujours dans Docker (commandes via `docker compose exec php`, pas de `symfony serve`) (2026-11-27).
- Traçabilité : la session principale (jamais un sous-agent) rédige une fiche `documentation-dev/` par action ou enchaînement, selon `_modele.md`, à partir des comptes rendus « Fin de mission » normalisés des agents ; `redacteur-docs` se limite à `docs/` et `README.md` (2026-11-30).
- Famille d'instruments : **violons et violoncelles** (source : `README.md`, reporté le 2026-12-01).
- Public cible : **passionnés de musique et collectionneurs d'instruments rares** ; vente de matériel pour violon et violoncelle (source : `README.md`, reporté le 2026-12-01).
- Langues de la future traduction : **anglais, espagnol, néerlandais** (source : `README.md`, reporté le 2026-12-01).
- Catégories de produits : **arbre à 2 niveaux par instrument** (ADR 0001, option A acceptée) — racines Violon, Violoncelle, Entretien et divers ; 13 sous-catégories (liste dans `docs/architecture/database-schema.md` §3.2) ; produit rattaché à une seule sous-catégorie (2026-12-03).
- LiipImagine : driver `gd` (Imagick non installé) (2026-12-03).
- Mise à jour auto : à chaque session, `docker compose up -d --build --pull always` via hook SessionStart ; pas de `composer update` automatique ni de Dependabot (2026-12-03).
- Conventions du modèle de données (ADR 0002) : UUIDv7 pour toutes les entités (y compris `Category` et `OrderItem`), montants `int` en centimes, `OrderItem` en `readOnly` sans setter, statut via `OrderStatus` sans `setStatus()` public, table `orders`, FK `RESTRICT` par défaut ; détail dans `docs/architecture/database-schema.md` (2026-12-03).
- Modèle (réponses de l'utilisateur, 2026-12-03) : compte obligatoire pour commander (pas d'invité) ; prix TTC, sans TVA détaillée ni frais de port ; prénom et nom obligatoires ; suppression d'un compte ayant des commandes interdite ; pas de vérification d'email ; pas d'avis clients ni de liste de souhaits.
- Images : plusieurs images par produit via l'entité `ProductImage` (`imageFilename` VARCHAR(255), `position`, image principale = position la plus basse), plus de colonne image sur `Product` ; `OrderItem.productImage` copie l'image principale (ADR 0003, 2026-12-03).
- Adresses : livraison et facturation copiées dans `Order` via l'embeddable `PostalAddress` (`shipping_*`, `billing_*`), sans carnet d'adresses (ADR 0004, 2026-12-03).
- Champs collection sur `Product`, tous optionnels : `makerName` (luthier), `yearMade` (smallint), `provenance` (texte), `hasCertificate` et `isRare` (booléens, défaut `false`) (2026-12-03).

## Points ouverts

- Cohérence en mémoire : `Category::setParent()` n'ajoute pas l'enfant à `parent.children`, et `new Product(...)` s'ajoute à `category.products` avant persist — les validateurs voient des collections incomplètes avant rechargement ; à prendre en compte pour les formulaires / EasyAdmin (étape 11).

- Certificat d'authenticité : simple mention oui/non (retenu) ou document joint consultable en privé ? Pays de livraison acceptés (France, UE, monde ; par défaut tout code ISO) ? — à confirmer par l'utilisateur, non bloquant (`docs/architecture/database-schema.md` §7).
- `~/.docker/config.json` (WSL) : retirer `credsStore: desktop.exe` durablement ou garder le contournement `DOCKER_CONFIG` — à décider par l'utilisateur.
- `JOURNAL.MD` et `JOURNAL.md` coexistent à nouveau (l'éditeur de l'utilisateur écrit dans `JOURNAL.MD` ; `README.md` pointe vers `JOURNAL.md`) : l'utilisateur choisit le nom à garder — Claude n'y touche pas.
