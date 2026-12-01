# Cahier des charges — TP-WEB2026 Symfony With Claude

Nov 30, 2026 · @Michaël Pitz

## 1. Contexte

Les apprenants des 2 classes Webdev 2026 du CF2m construisent, avec Claude Code, un site e-commerce factice d'instruments de musique en Symfony 7.4 LTS. Le site est un bac à sable : le code vise la qualité production, mais paiement, expédition et emails sont simulés.

- **Dépôt de référence :** [TP-WEB2026-Symfony-With-Claude](https://github.com/WebDevCF2m2026/TP-WEB2026-Symfony-With-Claude), forké par chaque stagiaire.
- **Langue :** tout en français (code commenté, messages de validation, commits, documentation). Traduction en langues étrangères dans un second temps.
- **À décider par chaque stagiaire ****avant l'étape 4 :** la famille d'instruments, le public cible, les langues de traduction. Ces choix sont reportés dans le `README.md` et dans `.claude/MEMORY.md`.

## 2. Objectifs

Le TP doit produire un e-commerce complet en préproduction et apprendre à piloter un projet réel avec Claude Code.

**Objectifs fonctionnels**

- Présenter et vendre (fictivement) une famille d'instruments choisie par stagiaire.
- Couvrir le parcours complet : catalogue, compte, panier, commande, paiement simulé, email de confirmation, back-office.

**Objectifs pédagogiques**

- Maîtriser Symfony 7.4 LTS, Doctrine, Symfony UX et EasyAdmin dans un environnement Docker.
- Appliquer des règles de qualité production : typage strict, transactions, machine à états, tests.
- Travailler avec Git par branches et pull requests, en relisant chaque `git diff`.
- Utiliser Claude Code avec méthode : `CLAUDE.md`, mémoire projet, sous-agents spécialisés, choix du modèle selon la tâche.

## 3. Périmètre fonctionnel

Sept modules sont attendus dans la version de préproduction ; Stripe, l'expédition réelle et la traduction viennent plus tard.

| Module | Fonctionnalités attendues | Règle imposée |
| --- | --- | --- |
| Catalogue | Liste des produits, page détail, miniatures d'images | URL avec UUID ; contrôleurs maigres |
| Comptes | Inscription, connexion, déconnexion, rôles `ROLE_USER` / `ROLE_ADMIN` | Mots de passe hachés, CSRF |
| Panier | Ajout, modification des quantités, suppression, sous-total en direct | Live Components uniquement, aucun `fetch()` manuel |
| Commande | Création depuis le panier, lignes figées au moment de l'achat | Transaction ; snapshot `OrderItem` |
| Paiement factice | Écran à 3 boutons : Succès, Échec (message flash, retour checkout), Abandon | Derrière `PaymentGatewayInterface` |
| Après paiement | Décrémentation du stock, email de confirmation visible dans Mailpit | `EventSubscriber` sur `workflow.order_process.completed.pay` |
| Back-office | Dashboard, CRUD produits avec upload d'image, utilisateurs, commandes en lecture seule avec transitions | EasyAdmin 5, accès `ROLE_ADMIN` |

**Cycle de vie d'une commande** (`state_machine` `order_process`) : `cart` → `pending_payment` → `paid` → `shipped`, avec les sorties `cancelled` et `refunded`. Le statut ne change jamais par `setStatus()` : uniquement par transitions.

**Hors périmètre de cette version :** Stripe en mode test, expédition et remboursement simulés, traduction, mise en production.

## 4. Exigences techniques

La stack est imposée et identique pour tous les stagiaires ; toute commande s'exécute dans le conteneur `php` (`docker compose exec php ...`).

| Couche | Choix imposé |
| --- | --- |
| Framework | Symfony 7.4 LTS (`--webapp`) |
| Langage | PHP 8.5+, `declare(strict_types=1);` dans chaque fichier |
| Base de données | MariaDB 11.4, Doctrine ORM 3.x, migrations obligatoires |
| Front-end | Twig + AssetMapper + ImportMap (aucun Node.js / Webpack), Symfony UX (`ux-twig-component`, `ux-live-component`, `ux-turbo`) |
| Images | VichUploaderBundle + LiipImagineBundle, fichiers dans `public/uploads/products/` |
| Back-office | EasyAdminBundle 5 |
| Données de démo | doctrine-fixtures-bundle + zenstruck/foundry (en `--dev`) |
| Environnement de dev | Docker sous WSL2 (Windows 11) : `nginx`, `php` 8.5-fpm, `database`, `phpmyadmin`, `mailer` (Mailpit) ; ports 8000, 8080, 8025 |

**Modèle de données**

- Entités minimales : `User`, `Product`, `Order`, `OrderItem` ; une catégorie ou un type d'instrument est à décider par stagiaire.
- Clés primaires en UUIDv7 pour `Product`, `Order` et `User`.
- Montants en centimes, type `int` (1999 = 19,99 €) ; le type `float` est interdit.
- Images : seul `imageFilename` (`VARCHAR(255)`) est stocké, jamais de BLOB.
- `OrderItem` est immuable et copie `productName`, `productImage` et `unitPriceInCents` au moment de l'achat.
- Statut de commande porté par l'enum `App\Enum\OrderStatus` (BackedEnum).
- Jamais de `doctrine:schema:update --force`.

**Conventions de code**

- Contrôleurs maigres : la logique métier va dans des services ou handlers.
- Entrées validées par `#[MapRequestPayload]`, `#[MapQueryString]`, `#[MapEntity]` et des DTO en `readonly class`.
- Injection par promotion de propriétés (`private readonly ...`).
- Panier géré par `App\Service\CartService` en session, sous forme `[productUuid => quantity]`.

## 5. Sécurité et qualité

Chaque fonctionnalité sensible passe par un audit de sécurité, et toute modification de code se termine par les tests et les lints.

**Sécurité**

- Mots de passe hachés, protection CSRF sur tous les formulaires, contrôle d'accès par rôle.
- Back-office réservé à `ROLE_ADMIN`.
- Uploads d'images contrôlés (type, taille, nom de fichier).
- UUID dans les URL publiques plutôt que des identifiants séquentiels.
- Aucun secret committé : `.env.local` reste hors du dépôt.
- Audit par l'agent `auditeur-securite` après l'authentification, le paiement et avant la préproduction.

**Qualité**

- Tests PHPUnit sur les parties critiques : panier, commande, paiement (3 scénarios), stock.
- Lints obligatoires : `lint:container`, `lint:twig`, `lint:yaml`.
- Workflow vérifiable par `workflow:dump order_process`.
- Optionnel, à décider par le stagiaire : PHPStan et PHP-CS-Fixer.
- Intégration continue GitHub Actions à chaque push et pull request : installation, lints, migrations sur base de test, PHPUnit.

## 6. Méthode de travail avec Claude Code

Claude Code rédige et vérifie le code, mais l'apprenant reste responsable : Claude ne crée ni branche ni commit.

**Cycle par étape**

1. Créer une branche dédiée (ex. `feature/03-docker`).
2. `/clear` : une étape = une conversation.
3. Pour les étapes structurantes (4, 8, 9, 10) : mode plan (`Shift+Tab`) ou agent `architecte` avant de coder.
4. Terminer par l'agent `verificateur`, relire le `git diff`, committer soi-même.
5. Vérifier la note dans `documentation-dev/` et la mise à jour de `.claude/MEMORY.md`.
6. `/code-review` avant chaque pull request.

**Sous-agents et modèles** : prendre le modèle le moins coûteux capable de faire la tâche ; en cas de doute, le niveau supérieur.

| Modèle | Agents | Usage |
| --- | --- | --- |
| Haiku | `verificateur`, `redacteur-docs`, `admin-crud` | Tests et lints, documentation, CRUD EasyAdmin simple |
| Sonnet | `dev-symfony`, `migrations`, `testeur`, `devops` | Développement courant, migrations, tests, Docker et CI |
| Opus | `architecte`, `auditeur-securite`, `debogueur` | Conception, audit de sécurité, bugs complexes |

**Traçabilité** : chaque action donne une note `documentation-dev/YYYY-MM-DD_HH-MM_Description-courte.md` (date, fichiers modifiés, résumé, raison, `Agent: <nom> <Modele: ...>`). Les décisions du stagiaire vont dans `.claude/MEMORY.md` ; Claude n'invente rien qui n'a pas été décidé.

## 7. Livrables, étapes et évaluation

Le livrable final est un site déployé en préproduction sur VPS, avec son dépôt GitHub documenté et une CI verte.

**Livrables**

- Dépôt GitHub (fork) avec historique de branches et pull requests.
- `README.md` complété (famille d'instruments, public cible, langues).
- Stack Docker fonctionnelle (`compose.yaml`, dossier `docker/`).
- Application conforme aux sections 3 à 5, avec fixtures de démo réalistes.
- Documentation : `docs/architecture/` (overview, schéma BDD, ADR), `docs/devops/` (Docker, GitHub Actions, préproduction VPS), notes `documentation-dev/`.
- Pipeline GitHub Actions et site accessible en préproduction.

**Étapes** (détail dans [PLAN.md](https://github.com/WebDevCF2m2026/TP-WEB2026-Symfony-With-Claude/blob/main/PLAN.md))

| Étape | Contenu | Agents principaux |
| --- | --- | --- |
| 0 | Décisions : instruments, public cible, langues | — |
| 1 | Stack Docker de dev | `devops` |
| 2 | Squelette Symfony 7.4 LTS | `dev-symfony` |
| 3 | Installation des bundles | `dev-symfony` |
| 4 | Modèle de données | `architecte`, `dev-symfony`, `migrations` |
| 5 | Données de démo (Foundry) | `testeur` |
| 6 | Catalogue public | `dev-symfony` |
| 7 | Authentification | `dev-symfony`, `auditeur-securite` |
| 8 | Panier Live Components | `dev-symfony`, `testeur` |
| 9 | Commande et workflow `order_process` | `architecte`, `dev-symfony`, `testeur` |
| 10 | Paiement factice | `dev-symfony`, `testeur`, `auditeur-securite` |
| 11 | Back-office EasyAdmin | `admin-crud` |
| 12 | Qualité, sécurité, documentation | `testeur`, `auditeur-securite`, `redacteur-docs` |
| 13 | CI et préproduction | `devops`, `verificateur` |



**Critères d'évaluation**

**Principal**

- Usage maîtrisé de Claude Code : branches propres, `git diff` relus, notes `documentation-dev/`, `MEMORY.md` à jour.
- Parcours d'achat complet fonctionnel, avec les 3 scénarios de paiement et l'email dans Mailpit.

**Secondaire**

- Respect des règles imposées : centimes en `int`, UUIDv7, snapshot `OrderItem`, transitions de workflow, aucun `fetch()` manuel.

* Tests et lints au vert, CI fonctionnelle.
* Sécurité : authentification, CSRF, contrôle d'accès, uploads, secrets.

**Dates**

- 30 novembre  au 14 décembre
- Travail individuel.
