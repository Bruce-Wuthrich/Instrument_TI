# CI GitHub Actions et préparation de la préproduction (étape 13)

- **Date** : 2026-12-08 15:56
- **Branche** : feature_14_ci_github

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | décisions de l'utilisateur (VPS, Docker Compose de prod, Mailpit privé), orchestration, transmission des consignes entre agents, mise à jour de `MEMORY.md` et `PLAN.md`, rédaction de la fiche |
| devops | sonnet | CI `.github/workflows/ci.yml`, stack de préproduction (`compose.prod.yaml`, `Dockerfile.prod`, Caddy, nginx, php prod, worker), points de dev en attente, docs `vps-preprod.md` et `github-actions.md` : OK (commandes de la CI rejouées en local, smoke test sur une stack jetable) |
| dev-symfony | sonnet | interrupteur `APP_FAKE_PAYMENT_ENABLED`, limiteurs de débit sur `/commande` et `/paiement/*`, vérification `--no-dev` : OK (513 tests) — en parallèle de devops |
| auditeur-securite | opus | audit avant préproduction : 0 critique, 1 élevée (P1), 3 moyennes (P2 à P4), 7 basses (P5 à P11), 6 informations ; points « Avant préproduction » clos sauf la CSP avec nonces |
| dev-symfony | sonnet | P1 : `DEMO_PASSWORD` et garde-fou des fixtures (`DemoPasswordGuard`, `DEMO_STRICT`), commandes `app:user:password` et `app:user:promote`, dépréciation Doctrine `SortDirection` |
| devops | sonnet | P1 (côté compose et doc, service `demo` déplacé dans `compose.demo.yaml`) et P2 à P11, I3, I6 : OK (smoke test sur une stack jetable, puis destruction) |
| verificateur | haiku | OK : 531 tests et 3079 assertions ; PHPStan 0 ; CS-Fixer 0 sur 150 fichiers ; lints, `schema:validate` et `workflow:dump` OK ; `composer validate` et `audit` OK ; YAML de la CI et de `compose.prod.yaml` valides ; aucun secret réel versionné |

**Échecs et reprises** :
- `devops` a dû placer le service `demo` dans `compose.demo.yaml` : `${DEMO_PASSWORD:?}` dans `compose.prod.yaml` faisait échouer tout `config` ou `up`.
- `dev-symfony` a corrigé deux de ses propres tests (P1) ; la suite complète a ensuite été validée par `verificateur`.
- Un script mal délimité de `devops` est resté sans effet.

## Fichier(s) modifié(s)

- `.github/workflows/ci.yml` — créé
- `.dockerignore` — créé
- `.env.prod.example` — créé
- `compose.prod.yaml` — créé
- `compose.demo.yaml` — créé
- `docker/Dockerfile.prod` — créé
- `docker/caddy/Caddyfile` — créé
- `docker/nginx/prod.conf` — créé
- `docker/php/prod.ini` — créé
- `docker/php/prod-fpm.conf` — créé
- `docker/mariadb/init/01-base-de-test.sql` — créé
- `docker/php/Dockerfile` — modifié
- `compose.yaml` — modifié
- `.env` — modifié
- `.env.test` — modifié
- `config/packages/framework.yaml` — modifié
- `config/packages/rate_limiter.yaml` — modifié
- `config/packages/twig.yaml` — modifié
- `config/services.yaml` — modifié
- `src/Command/UserPasswordCommand.php` — créé
- `src/Command/UserPromoteCommand.php` — créé
- `src/EventListener/FakePaymentSwitchListener.php` — créé
- `src/EventListener/PaymentRateLimitListener.php` — créé
- `src/Service/DemoPasswordGuard.php` — créé
- `src/DataFixtures/AppFixtures.php` — modifié
- `src/Entity/Category.php` — modifié
- `src/Entity/Product.php` — modifié
- `src/Factory/UserFactory.php` — modifié
- `src/Story/AppStory.php` — modifié
- `templates/rate_limit/too_many_requests.html.twig` — créé
- `templates/order/show.html.twig` — modifié
- `tests/Command/UserCommandsTest.php` — créé
- `tests/Controller/LimitesPaiementTest.php` — créé
- `tests/Service/DemoPasswordGuardTest.php` — créé
- `tests/Story/FixturesRefusTest.php` — créé
- `docs/devops/vps-preprod.md` — créé
- `docs/devops/github-actions.md` — créé
- `docs/devops/docker-setup.md` — modifié
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-08_15-56_CI-et-preproduction-etape-13.md` — créé

## Résumé des changements

### CI GitHub Actions

Elle se lance sur `push` et `pull_request`, avec des permissions en lecture seule et des actions épinglées par SHA.

- **Job `qualite`**, sur PHP 8.5 avec MariaDB 11.4 :
  - `composer validate` et `composer audit` ;
  - les trois lints et `workflow:dump` ;
  - les migrations sur la base de test et `schema:validate` ;
  - PHPStan, CS-Fixer en dry-run, puis PHPUnit.
- **Job `images-prod`** : construction des images de prod, `nginx -t`, contrôle de l'image (aucun outil de dev, code non inscriptible) et `compose config`.

### Préproduction (prête, non déployée)

`compose.prod.yaml` regroupe les services suivants :

- **Caddy** : seul service public, HTTPS Let's Encrypt, HSTS, journal de l'IP cliente.
- **nginx** : réseaux séparés `front` et `back`. Les uploads ne servent que des images.
- **php** : `APP_ENV=prod`, code `root:root` en lecture seule (seuls `var/`, `uploads/` et `media/` sont inscriptibles), sans `git` ni `composer`.
- **worker** : Messenger.
- **MariaDB** : privée, `root` limité à localhost.
- **Mailpit** : sur 127.0.0.1, accessible par tunnel SSH.

Il n'y a pas de phpMyAdmin. Le service de démo est dans `compose.demo.yaml` et exige un `DEMO_PASSWORD` fort. Un `basic_auth` optionnel peut protéger tout le site.

Côté application :

- Le paiement factice se coupe avec `APP_FAKE_PAYMENT_ENABLED=0` : les routes `/paiement/*` répondent alors 404.
- Les limiteurs autorisent 10 requêtes par minute et par utilisateur sur `POST /commande` et `/paiement/*`, avec une réponse 429 au-delà.
- `framework.yaml` en `when@prod` : `trusted_proxies`, `trusted_headers` (sans `x-forwarded-port`), `trusted_hosts`, cookies sécurisés.
- Nouvelles commandes `app:user:password` et `app:user:promote`.

Le guide pas à pas `docs/devops/vps-preprod.md` couvre :

- SSH durci via `sshd_config.d` ;
- le pare-feu et la publication en IPv4 seul ;
- les secrets dans `.env.prod.local` ;
- les données de démo ;
- les sauvegardes chiffrées avec `age` ;
- la mise à jour.

### Dev

- Images épinglées.
- Base `app_test` créée par un script d'init (volume neuf).
- Volume `composer_cache` inscriptible.
- `APP_ENV` n'est plus forcé dans `compose.yaml`.

## Raison

Étape 13 de `PLAN.md` : la CI exigée par le cahier des charges et la préparation de la préproduction. L'utilisateur n'a pas encore de VPS, d'où une préparation seule, sans déploiement. L'audit de sécurité « avant préproduction » est obligatoire (CLAUDE.md §4.5).

## Vérification

`verificateur` : **OK**.

- 531 tests et 3079 assertions passent.
- PHPStan : 0 erreur. CS-Fixer : 0 fichier à corriger.
- `lint:container`, `lint:twig` (23 fichiers), `lint:yaml` (35 fichiers), `schema:validate` et `workflow:dump` sont OK.
- `composer validate --strict` est OK, et `composer audit` ne trouve aucune vulnérabilité.
- Le YAML de `ci.yml` est valide. `compose.prod.yaml` est valide seul et avec `compose.demo.yaml`.
- `/` répond 200 ; `/admin` en anonyme renvoie un 302.
- Aucun secret réel n'est versionné.

Restent à constater au premier push : l'exécution réelle de la CI.

Restent à constater sur le VPS : Let's Encrypt, l'IP cliente réelle, l'IPv6, SSH, les sauvegardes, l'email et `trusted_hosts` avec un vrai certificat.

## Mémoire

`.claude/MEMORY.md` :

- **Point de reprise** mis à jour.
- **Décisions** : préproduction, plus deux choix de Claude à confirmer (`basic_auth` optionnel, IPv4 seul).
- **À faire** : 8 points clos ; ajout de la CSP avec nonces, des vérifications sur le VPS, du premier push de la CI et de la revue périodique des SHA et des images.

## Message de commit proposé

```
ci: GitHub Actions et préparation de la préproduction (Docker Compose prod avec Caddy, worker, durcissement selon l'audit, interrupteur du paiement factice, limiteurs de débit, DEMO_PASSWORD, commandes app:user:*)
```
