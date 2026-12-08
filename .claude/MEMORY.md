# Mémoire du projet

Mémoire partagée et versionnée : décisions, préférences, points ouverts. À mettre à jour à la fin de chaque tâche significative.

## Point de reprise

- **2026-12-08 15:56** — Branche `feature_14_ci_github`. Étape 12 committée (`82b43b1`). **Étape 13 (CI et préparation de la préproduction) terminée, NON committée ; aucun déploiement** (pas encore de VPS). Ont travaillé dans l'ordre : `devops` et `dev-symfony` en parallèle, `auditeur-securite` (avant préproduction : 0 critique, 1 élevée P1, 3 moyennes, 7 basses), puis `dev-symfony` et `devops` en parallèle (correctifs P1 à P11), puis `verificateur`, qui a rendu OK (531 tests, 3079 assertions ; PHPStan 0 ; CS-Fixer 0 ; linters ; `composer audit` sans vulnérabilité ; YAML de la CI et `compose.prod.yaml` valides). Fiche : `documentation-dev/2026-12-08_15-56_CI-et-preproduction-etape-13.md`.
  - Préprod : `docker compose -f compose.prod.yaml --env-file .env.prod.local …` (Caddy HTTPS en frontal, nginx, php prod en lecture seule, worker, MariaDB, Mailpit sur 127.0.0.1) ; démo : ajouter `-f compose.demo.yaml`, `DEMO_PASSWORD` obligatoire. Nouvelles variables : `APP_FAKE_PAYMENT_ENABLED`, `DEMO_PASSWORD`, `DEMO_STRICT`, `TRUSTED_HOSTS`, `TRUSTED_PROXIES`, `DEMO_BASIC_AUTH_USER/HASH` (optionnelles). Commandes : `app:user:password <email> [--generate]`, `app:user:promote <email>`.
  - CI verte sur GitHub (2026-12-08, `d54a32a`) ; PR #2 fusionnée dans `main` (`bdf5e14`), CI verte sur `main` et sur la PR. **Prochaine étape** : le déploiement réel quand un VPS sera disponible (`docs/devops/vps-preprod.md`). Ensuite, « Plus tard » de `PLAN.md` (traduction, Stripe…).
  - Fin de journée (2026-12-08 16:14) : stack arrêtée (`docker compose down`, volumes conservés) ; le hook SessionStart la redémarre. `main` local en retard sur `origin/main` (faire `git checkout main && git pull`) ; `MEMORY.md` et `JOURNAL.md` modifiés, non committés.
- **2026-12-04 15:52** — Branche `feature_12_securité`. Étape 9 committée (`6823812`). **Étape 10 (paiement factice) terminée** (committée depuis : `3de57be`) : `PaymentGatewayInterface` + `FakePaymentGateway`, `PaymentProcessor` (verrous pessimistes), `OrderPaidSubscriber` (stock, `paidAt`), email après commit (Mailpit), `/paiement/{id}` (3 boutons, CSRF par issue). `auditeur-securite` passé (0 critique/élevée) ; M1, B1, B5 et B6 corrigés. `verificateur` OK (255 tests, 3 passages). Commit proposé : `feat: paiement factice (passerelle, PaymentProcessor, stock et email au paiement) et correctifs d'audit`. Fiche : `documentation-dev/2026-12-04_15-52_Paiement-factice-etape-10.md`.
  - Second poste (maison, `/home/bruce/Instrument_TI`) installé le 2026-12-04 ; hook SessionStart déclaré dans `.claude/settings.local.json` (non versionné : à recréer sur chaque poste).
  - État : 255 tests PHPUnit verts (base `app_test`, `APP_ENV=test` forcé dans `tests/bootstrap.php`) ; base de dev chargée (16 catégories, 52 produits, 91 images, comptes `admin@instruments.test` / `client@instruments.test`, mot de passe `password`) ; routes `/`, `/catalogue`, `/catalogue/{slug}`, `/produit/{uuid}`, `/connexion`, `/deconnexion` (POST + CSRF), `/inscription`, `/compte`, `/panier`, `/commande`, `/commande/{uuid}`, `/paiement/{uuid}` ; démo : 6 commandes (3 `pending_payment`, 1 `paid`, 1 `shipped`, 1 `cancelled`), aucune en `cart`.
  - Étape 11 réalisée le 2026-12-08 (voir l'entrée au-dessus). Points d'audit M4 et B2 traités dans le back-office.
  - Stack : démarrée et images rafraîchies automatiquement par le hook SessionStart (`.claude/hooks/docker-up.sh`). Composer : `docker compose exec -e COMPOSER_CACHE_DIR=/tmp/composer-cache php composer ...` tant que le volume reste à root.
  - Décisions en attente de l'utilisateur (non bloquantes) : mise à jour de CLAUDE.md §4.1 (`ProductImage`) ; certificat oui/non ou document joint.
- **Astuces d'exécution** : depuis Git-Bash, préfixer `MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/instruments_TI bash -c '...'`. Tant que `~/.docker/config.json` contient `"credsStore": "desktop.exe"`, exporter `DOCKER_CONFIG=/tmp/dockercfg` (avec `config.json` = `{}`) avant `docker compose`.

## À faire

- [x] Créer la stack Docker de dev (`compose.yaml` : `nginx`, `php` 8.5-fpm, `database` MariaDB 11.4, `phpmyadmin`, `mailer` Mailpit) — agent `devops` (2026-12-01)
- [x] Épingler les tags d'images non figés (`php-extension-installer:latest`, `composer:2`, `mailpit:latest`, `phpmyadmin:5`) avant la CI (fait à l'étape 13, 2026-12-08)
- [x] Générer le squelette Symfony 7.4 LTS `--webapp` — agent `dev-symfony` (2026-12-01)
- [x] Rendre le volume `composer_cache` inscriptible par l'utilisateur `app` (actuellement root) — agent `devops` (fait à l'étape 13 ; volume existant d'un autre poste : `docker compose run --rm --user root php chown -R app:app /home/app/.composer`, voir `docker-setup.md` §7.1)
- [x] Régénérer `APP_SECRET` dans `.env.local` : l'audit de l'étape 12 (A1) a montré que l'ancienne valeur, compromise (`c855a1a`), était encore active ; régénérée par Claude et cache vidé (2026-12-08). En préproduction : `secrets:set APP_SECRET` — agent `devops`
- [x] Installer les bundles de la stack (Vich, Liip, EasyAdmin 5, Symfony UX, fixtures + Foundry) — agent `dev-symfony` (2026-12-03)
- [ ] Mettre à jour CLAUDE.md §4.1 : `imageFilename` est sur `ProductImage` (ADR 0003), plus sur `Product` — accord de l'utilisateur demandé
- [x] Vérifier à l'exécution que Vich renseigne `ProductImage.imageFilename` avant l'INSERT — OK aux fixtures (2026-12-03)
- [x] Rendre la base de test reproductible : script d'init MariaDB (`CREATE DATABASE app_test` + `GRANT` à `app`), aujourd'hui créée à la main en root — agent `devops` (fait à l'étape 13 : `docker/mariadb/init/01-base-de-test.sql`, exécuté seulement sur un volume neuf)
- [x] `compose.yaml` force `APP_ENV=dev` dans le conteneur php : contourné dans `tests/bootstrap.php` (force `APP_ENV=test`) ; à revoir côté Docker — agent `devops` (fait à l'étape 13 : `APP_ENV` retiré de `compose.yaml`)
- [x] Dépréciations LiipImagine : `twig.mode: lazy` (2026-12-03)
- [ ] Extraire les textes des templates vers des clés de traduction (`|trans`) avant d'ajouter EN / ES / NL
- [ ] Test de la garde des en-têtes Live (`CartTest`) : appelle par réflexion une méthode privée de `LiveComponentSubscriber` ; à revoir si une montée de version d'UX le casse
- [ ] Accessibilité du menu de catégories (sous-menus au survol en CSS seul, sans accès clavier ni tactile)
- [x] Avant préproduction (audit étape 7) : `trusted_*`, `cookie_secure`, `APP_ENV=prod`/`APP_DEBUG=0`/`display_errors=Off`, HSTS, ni phpMyAdmin ni Mailpit publics, `--no-dev` vérifié — clos à l'étape 13 (audit avant préproduction, 2026-12-08)
- [ ] CSP avec nonces (aujourd'hui en Report-Only, en dev comme en préproduction) — agent `dev-symfony` / `devops`
- [ ] Réinitialisation du mot de passe (absente) ; modification du profil (« Mes commandes » fait à l'étape 9)
- [ ] Commande console `app:orders:cancel-expired` (transition `cancel` des commandes `pending_payment` de plus de 24 h, `app.order_payment_ttl`), planifiée via Scheduler
- [x] `#[IsGranted('ROLE_ADMIN')]` sur le `DashboardController` et test du 403 réel sur `/admin` (étape 11, 2026-12-08)
- [ ] Back-office : vérifier `upload_max_filesize` / `post_max_size` (PHP) et `client_max_body_size` (nginx) par rapport aux images de 2 Mo × N ; modale de confirmation sur les boutons Expédier / Rembourser / Annuler (sans JS inline, CSP) ; après un conflit de verrou, la saisie de l'admin est perdue (retour à la liste)
- [x] Rédiger `docs/devops/docker-setup.md` et `docs/architecture/overview.md` — agent `redacteur-docs` (2026-12-08)
- [ ] ADR de la copie des images de commande dans `uploads/orders/` (décision A2 du 2026-12-08) — agent `architecte`
- [ ] Audit étape 12, reporté : A10 remboursement via `PaymentGatewayInterface::refund()` (avec Stripe) ; A11 vérifié à l'étape 13, aucune route `admin_ea_ui_kit_*` en prod
- [ ] Nettoyer `var/test-uploads/` (copies d'images de test qui s'accumulent, ignorées par Git)
- [x] CI : lancer PHPStan (après `cache:warmup`) et `php-cs-fixer fix --dry-run` en plus de PHPUnit et des lints (fait à l'étape 13)
- [x] Mettre en place la CI GitHub Actions (préproduction) (fait à l'étape 13 : `.github/workflows/ci.yml`, pas encore exécutée sur GitHub)
- [x] Audit étape 10, préproduction : M2 limiter `FakePaymentController` / `FakePaymentGateway` aux environnements de démo (`#[When]` ou variable) + limiteur de débit sur `/paiement/*` ; B3 limiteur de débit sur le POST `/commande` ; worker `messenger:consume async` supervisé en prod (emails asynchrones) — agent `devops` / `dev-symfony` (fait à l'étape 13 : interrupteur `APP_FAKE_PAYMENT_ENABLED`, limiteurs 10/min, service `worker`)
- [ ] Audit étape 10, Stripe (M3) : confirmer uniquement par webhook signé (composant Webhook), vérifier montant et devise, idempotence par identifiant d'événement, retirer `$issue` de `PaymentGatewayInterface::confirm()`
- [ ] Préproduction, à vérifier sur le VPS (quand il existera) : Let's Encrypt, IP cliente réelle derrière Caddy, absence d'IPv6 (`curl -6`), durcissement SSH (`sshd -T`), sauvegardes `age` et restauration, cookie `Secure`, email via le worker et Mailpit par tunnel SSH, `trusted_hosts` avec un vrai certificat — suivre `docs/devops/vps-preprod.md`
- [x] CI GitHub Actions verte (run `48089365596`, commit `d54a32a`, 2026-12-08), après correction de la limite d'upload. L'API publique donne l'état des étapes, pas les journaux (installer `gh` et `gh auth login` pour les lire)
- [ ] Revue périodique des SHA des actions GitHub et des images de base (pas de Dependabot, décision du 2026-12-03)
- [ ] Tests : `php bin/phpunit` (le fichier `bin/phpunit` n'est pas exécutable) ; ne jamais lancer deux suites en parallèle (base `app_test` partagée)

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
- Workflow `order_process` (ADR 0005) : marking store dédié `App\Workflow\OrderStatusMarkingStore` (le store `method` de Symfony 7.4 exige un setter public) ; places = `OrderStatus::*` ; transitions `checkout`, `pay`, `cancel` (cart/pending_payment), `ship`, `refund` (paid/shipped), pas de `fail` ; `cart` transitoire, jamais persistée (commande créée et flushée en `pending_payment` par `OrderPlacer`, en transaction) ; pas de réservation de stock, garde `pay` (existant, publié, stock suffisant) + verrou pessimiste à l'étape 10 ; empreinte du panier contre les changements et la double soumission ; aucune migration (2026-12-04).

- Commande (réponses de l'utilisateur, 2026-12-04) : livraison vers l'UE (27 pays) + Suisse + Royaume-Uni (paramètre `app.shipping_countries`), facturation tous pays ; pas de réservation de stock (décrément au paiement, garde `pay`) ; commandes `pending_payment` à annuler après 24 h (`app.order_payment_ttl`, tâche planifiée plus tard) ; pas d'annulation par le client à l'étape 9 (bouton « Abandon » du paiement factice à l'étape 10).
- Montants (audit étape 10, M1 — choix de l'utilisateur, 2026-12-04) : colonnes `INT` conservées ; prix d'un produit plafonné à 5 M€ (500 000 000 centimes, validation) et commande refusée si le total dépasse 20 M€ (2 000 000 000 centimes, garde `checkout`).
- Back-office (réponses de l'utilisateur, 2026-12-08) : commandes en lecture seule + actions `ship`, `refund` (paid/shipped, sans remise en stock automatique) et `cancel` (pending_payment) via le workflow ; M4 réglé par verrou optimiste `#[ORM\Version]` sur `Product` (migration) ; utilisateurs : liste, détail, édition prénom / nom / email / rôles, ni création ni mot de passe, suppression interdite si commandes, un admin ne peut pas retirer son propre `ROLE_ADMIN` ; CRUD `Category` (suppression refusée si produits ou sous-catégories).
- Outils de qualité (choix de l'utilisateur, 2026-12-08) : PHPStan (niveau 6, extensions Symfony + Doctrine) et PHP-CS-Fixer (règles Symfony) en `--dev` ; pas de mesure de couverture (pcov non retenu).
- Images des commandes (audit étape 12, A2 — choix de l'utilisateur, 2026-12-08) : au passage de la commande, l'image principale est copiée dans `public/uploads/orders/` (`OrderItem.productImage` pointe vers cette copie, indépendante du catalogue) ; un produit déjà vendu (référencé par un `OrderItem`) ne peut plus être supprimé, seulement dépublié.
- Préproduction (réponses de l'utilisateur, 2026-12-08) : pas encore de VPS, donc on prépare seulement (CI, config de prod, `docs/devops/vps-preprod.md`) ; déploiement par Docker Compose de prod (`compose.prod.yaml` : nginx, php-fpm `APP_ENV=prod`, MariaDB ; ni phpMyAdmin ni Mailpit publics) ; emails capturés par un Mailpit privé (accès par tunnel SSH) ; c'est l'utilisateur qui lance les commandes sur le serveur, Claude ne s'y connecte pas.
- Préproduction (choix de Claude, à confirmer par l'utilisateur, 2026-12-08) : `basic_auth` Caddy optionnel et désactivé par défaut (pour ne pas gêner la démonstration aux évaluateurs) ; publication en IPv4 seul tant que l'IPv6 n'est pas configuré dans Docker.
- Journal : un seul fichier, `JOURNAL.md` (minuscules) ; doublon `JOURNAL.MD` supprimé par l'utilisateur. Claude ne lit ni ne modifie le journal (2026-12-08).

## Points ouverts

- Cohérence en mémoire : `Category::setParent()` n'ajoute pas l'enfant à `parent.children` (`new Product(...)` ne s'ajoute plus à `category.products`) ; sans effet sur EasyAdmin, dont les validateurs relisent les collections en base (étape 11).

- Certificat d'authenticité : simple mention oui/non (retenu) ou document joint consultable en privé ? — à confirmer par l'utilisateur, non bloquant (`docs/architecture/database-schema.md` §7).
- `~/.docker/config.json` (WSL) : retirer `credsStore: desktop.exe` durablement ou garder le contournement `DOCKER_CONFIG` — à décider par l'utilisateur.
