# Mémoire du projet

Mémoire partagée et versionnée : décisions, préférences, points ouverts. À mettre à jour à la fin de chaque tâche significative.

## Point de reprise

- **2026-12-04 14:28** — Branche `feature_10_panier`. **Étape 8 (panier) terminée, NON committée** : `CartService`, composants Live `AddToCartButtonComponent` / `CartCounterComponent` / `CartLiveComponent`, page `/panier` (anonymes acceptés, « Commander » désactivé). `verificateur` OK. Commit proposé : `feat: panier en session (CartService) avec composants Live (ajout, compteur, page /panier)`. Fiche : `documentation-dev/2026-12-04_14-28_Panier-etape-8.md`. Aussi non committé : le hook `docker-up.sh` rendu portable (fiche `2026-12-04_14-10_Installation-poste-maison.md`, commit `chore: hook de démarrage Docker indépendant du chemin du dépôt`).
  - Second poste (maison, `/home/bruce/Instrument_TI`) installé le 2026-12-04 ; hook SessionStart déclaré dans `.claude/settings.local.json` (non versionné : à recréer sur chaque poste).
  - État : 107 tests PHPUnit verts (base `app_test`, `APP_ENV=test` forcé dans `tests/bootstrap.php`) ; base de dev chargée (16 catégories, 52 produits, 91 images, comptes `admin@instruments.test` / `client@instruments.test`, mot de passe `password`) ; routes `/`, `/catalogue`, `/catalogue/{slug}`, `/produit/{uuid}`, `/connexion`, `/deconnexion` (POST + CSRF), `/inscription`, `/compte`, `/panier`.
  - **Prochaine étape : étape 9 (commande et workflow `order_process`)** — `architecte` (Opus) → `dev-symfony` → `testeur` : `state_machine` avec `OrderStatus`, création de la commande depuis le panier (snapshot `OrderItem`, transaction), connexion exigée, `access_control` à étendre ; le bouton « Commander » de `/panier` attend cette étape.
  - Stack : démarrée et images rafraîchies automatiquement par le hook SessionStart (`.claude/hooks/docker-up.sh`). Composer : `docker compose exec -e COMPOSER_CACHE_DIR=/tmp/composer-cache php composer ...` tant que le volume reste à root.
  - Décisions en attente de l'utilisateur (non bloquantes) : mise à jour de CLAUDE.md §4.1 (`ProductImage`) ; certificat oui/non ou document joint ; pays de livraison acceptés.
- **Astuces d'exécution** : depuis Git-Bash, préfixer `MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/instruments_TI bash -c '...'`. Tant que `~/.docker/config.json` contient `"credsStore": "desktop.exe"`, exporter `DOCKER_CONFIG=/tmp/dockercfg` (avec `config.json` = `{}`) avant `docker compose`.

## À faire

- [x] Créer la stack Docker de dev (`compose.yaml` : `nginx`, `php` 8.5-fpm, `database` MariaDB 11.4, `phpmyadmin`, `mailer` Mailpit) — agent `devops` (2026-12-01)
- [ ] Épingler les tags d'images non figés (`php-extension-installer:latest`, `composer:2`, `mailpit:latest`, `phpmyadmin:5`) avant la CI
- [x] Générer le squelette Symfony 7.4 LTS `--webapp` — agent `dev-symfony` (2026-12-01)
- [ ] Rendre le volume `composer_cache` inscriptible par l'utilisateur `app` (actuellement root) — agent `devops`
- [x] Régénérer `APP_SECRET` dans `.env.local` (ignoré par Git) — fait par l'utilisateur (confirmé le 2026-12-03) ; l'ancien reste lisible dans l'historique (`c855a1a`) : à considérer comme compromis
- [x] Installer les bundles de la stack (Vich, Liip, EasyAdmin 5, Symfony UX, fixtures + Foundry) — agent `dev-symfony` (2026-12-03)
- [ ] Mettre à jour CLAUDE.md §4.1 : `imageFilename` est sur `ProductImage` (ADR 0003), plus sur `Product` — accord de l'utilisateur demandé
- [x] Vérifier à l'exécution que Vich renseigne `ProductImage.imageFilename` avant l'INSERT — OK aux fixtures (2026-12-03)
- [ ] Rendre la base de test reproductible : script d'init MariaDB (`CREATE DATABASE app_test` + `GRANT` à `app`), aujourd'hui créée à la main en root — agent `devops`
- [ ] `compose.yaml` force `APP_ENV=dev` dans le conteneur php : contourné dans `tests/bootstrap.php` (force `APP_ENV=test`) ; à revoir côté Docker — agent `devops`
- [x] Dépréciations LiipImagine : `twig.mode: lazy` (2026-12-03)
- [ ] Extraire les textes des templates vers des clés de traduction (`|trans`) avant d'ajouter EN / ES / NL
- [ ] Test de la garde des en-têtes Live (`CartTest`) : appelle par réflexion une méthode privée de `LiveComponentSubscriber` ; à revoir si une montée de version d'UX le casse
- [ ] Accessibilité du menu de catégories (sous-menus au survol en CSS seul, sans accès clavier ni tactile)
- [ ] Avant préproduction (audit étape 7) : M2 `trusted_proxies` / `trusted_headers` / `trusted_hosts` + `cookie_secure: true` en `when@prod` ; F2 `APP_ENV=prod`, `APP_DEBUG=0`, `display_errors=Off`, image PHP sans `dev.ini` ; CSP avec nonces (retirer le Report-Only) ; HSTS en HTTPS ; ne pas déployer phpMyAdmin ni Mailpit ; vérifier `composer install --no-dev` + `cache:clear --env=prod` (factories/fixtures dans `src/`) — agent `devops`
- [ ] Réinitialisation du mot de passe (absente) ; modification du profil ; « Mes commandes » dans `/compte`
- [ ] `access_control` à étendre aux routes de commande / paiement (étapes 9-10) ; `#[IsGranted('ROLE_ADMIN')]` sur le futur `DashboardController` et test du 403 réel sur `/admin` (étape 11)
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
- Authentification : pas de remember_me ; login_throttling 5 échecs/min ; inscription limitée à 5/h/IP ; mot de passe ≥ 10 caractères + `PasswordStrength` MEDIUM + `NotCompromisedPassword` (skipOnError) ; message `UniqueEntity` conservé (risque d'énumération accepté, faute de vérification d'email) ; locale par défaut `fr` (2026-12-03).
- Panier : ouvert à tous (visiteurs anonymes compris, stocké en session) ; connexion exigée seulement au moment de commander (2026-12-03).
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
