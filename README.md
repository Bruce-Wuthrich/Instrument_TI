# TP-WEB2026-Symfony-With-Claude


### Accès locaux

- Site en français (via Nginx) : http://localhost:8000/fr
- Autres langues : http://localhost:8000/en (anglais), http://localhost:8000/es (espagnol), http://localhost:8000/nl (néerlandais)
- Racine : http://localhost:8000/ redirige (302) vers la langue préférée du navigateur, français par défaut
- Back-office EasyAdmin (français seul, sans préfixe de langue) : http://localhost:8000/admin
- phpMyAdmin : http://localhost:8080
- Mailpit (e-mails capturés) : http://localhost:8025

### Commandes

Les commandes s'exécutent depuis la racine du dépôt (dans WSL, voir ci-dessous).

#### Docker

```bash
docker compose up -d --build          # démarrer la stack (construit l'image php si besoin)
docker compose down                   # arrêter et supprimer les conteneurs
docker compose ps                     # état des services
docker compose logs -f php            # suivre les logs d'un service (nginx, php, database, ...)
docker compose exec php bash          # ouvrir un shell dans le conteneur php
docker compose restart worker         # après une modification de code : le worker garde le code en mémoire (e-mails et planification)
docker compose build php              # reconstruire l'image php (ou : docker compose up -d --build php)
```

#### Données de démo (dev uniquement)

```bash
docker compose exec php php bin/console doctrine:fixtures:load -n   # (re)charge la base de démo
docker compose exec php php bin/phpunit                              # lance les tests (base `app_test`)
```

Le rechargement vide la base et `public/uploads/products/`, puis crée : 16 catégories (3 racines, 13 sous-catégories), 52 produits (1 à 3 images chacun, dont 4 pièces rares avec certificat), 7 utilisateurs et 6 commandes (3 en attente de paiement, 1 payée, 1 expédiée, 1 annulée).

| Compte | Email | Mot de passe | Rôle |
|--------|-------|--------------|------|
| Administrateur | `admin@instruments.test` | `password` | `ROLE_ADMIN` |
| Client | `client@instruments.test` | `password` | `ROLE_USER` |

Ces comptes et ce mot de passe sont **réservés au développement** : ne jamais les charger en préproduction ni en production. Les images de démo sont générées par `fixtures/generate-images.php` (GD, sans téléchargement) et stockées dans `fixtures/images/` ; les fixtures les copient via Vich vers `public/uploads/products/`.

#### Mot de passe oublié (dev)

Le lien « Mot de passe oublié ? » de la page de connexion envoie par e-mail un lien de réinitialisation valable 1 h (parcours détaillé dans [`docs/architecture/overview.md`](docs/architecture/overview.md), section 5.1). L'e-mail n'arrive que si le service `worker` tourne (`docker compose ps worker`) ; il est capturé dans Mailpit (http://localhost:8025). Après une modification du code : `docker compose restart worker`. Pour un compte de démo, le mot de passe peut aussi être changé en console : `docker compose exec php php bin/console app:user:password client@instruments.test`.

#### Compte client (dev)

Connecté, le client modifie son prénom, son nom et son e-mail sur `http://localhost:8000/fr/compte/profil`, et son mot de passe sur `http://localhost:8000/fr/compte/mot-de-passe`. Un changement d'e-mail ou de mot de passe déconnecte les autres sessions du compte et envoie un avis (à l'ancienne adresse pour un changement d'e-mail) : visible dans Mailpit si le service `worker` tourne. Parcours, limiteurs et règles : [`docs/architecture/overview.md`](docs/architecture/overview.md), section 5.2.

#### Paiement Stripe en mode test (dev, optionnel)

Par défaut, le paiement est la passerelle factice (`APP_PAYMENT_GATEWAY=fake`) : rien à configurer. Pour tester Stripe, en **mode test** uniquement :

1. Dans `.env.local` (jamais dans `.env`), copier les clés de **test** du tableau de bord Stripe :

   ```
   APP_PAYMENT_GATEWAY=stripe
   STRIPE_SECRET_KEY=sk_test_…
   STRIPE_WEBHOOK_SECRET=whsec_…      # affiché par stripe listen (étape 3)
   ORDER_PAYMENT_TTL=PT24H            # au moins PT1H avec Stripe
   ```

2. Le relais des webhooks lit sa clé dans un fichier dédié, non versionné (`compose.yaml`, audit P7) : `printf 'STRIPE_SECRET_KEY=sk_test_…\n' > .env.stripe-cli.local && chmod 600 .env.stripe-cli.local`.
3. Démarrer le relais, puis recopier le secret `whsec_…` qu'il affiche dans `STRIPE_WEBHOOK_SECRET` :

   ```bash
   docker compose --profile stripe up -d stripe-cli
   docker compose logs stripe-cli
   docker compose restart php worker
   ```

4. Payer avec la carte de test `4242 4242 4242 4242` (date future, CVC quelconque). La commande ne passe en « payée » qu'une fois le webhook traité par le service `worker`.

Les clés `sk_live_` sont refusées par l'application. Sans relais ni `worker`, la commande reste en attente de paiement. Détail (webhook, remboursements, revue manuelle) : [`docs/devops/docker-setup.md`](docs/devops/docker-setup.md) §3.2 et [`docs/architecture/overview.md`](docs/architecture/overview.md) section 7.

Prérequis des tests (une seule fois) : la base `app_test` doit exister et l'utilisateur `app` doit y avoir tous les droits.

#### Langues et traductions

Langues disponibles : **français** (langue de référence et langue par défaut), **anglais**, **espagnol** et **néerlandais**. Les URL publiques commencent par la langue (`/fr/catalogue`, `/en/catalogue`, `/es/catalogo`, `/nl/catalogus`) et les chemins sont traduits ; le sélecteur de langue est dans l'en-tête. Le back-office reste en français. Table des chemins : [`docs/architecture/overview.md`](docs/architecture/overview.md), section 9.

Les textes sont dans des fichiers YAML au format ICU :

| Fichier | Contenu |
|---------|---------|
| `translations/messages+intl-icu.{fr,en,es,nl}.yaml` | Interface publique (domaine `messages`) |
| `translations/validators+intl-icu.{fr,en,es,nl}.yaml` | Messages de validation des formulaires publics (domaine `validators`) |
| `translations/admin/validators+intl-icu.fr.yaml` | Messages du back-office, **français seul** |

Pour modifier ou ajouter une traduction :

1. Modifier la clé dans les fichiers des quatre langues (une clé ajoutée en `fr` doit exister en `en`, `es` et `nl` : `tests/I18n/TranslationParityTest` le vérifie). Les paramètres s'écrivent `{name}` et les pluriels `{count, plural, one {…} other {…}}`.
2. Vérifier la syntaxe et les clés manquantes :

```bash
docker compose exec php php bin/console lint:translations
docker compose exec php php bin/console debug:translation en --only-missing --domain=messages
docker compose exec php php bin/console debug:translation en --only-missing --domain=validators
```

Les clés `validation.admin.*` apparaissent comme manquantes en `en`, `es` et `nl` : c'est voulu, le back-office reste en français. Remplacer `en` par `es` ou `nl` pour les autres langues.

3. Lancer les tests de langues : `docker compose exec php php bin/phpunit tests/I18n`.

Le contenu du catalogue (noms, descriptions, slugs de catégorie) se traduit dans le back-office, onglets « Anglais », « Espagnol » et « Néerlandais » des fiches Produit et Catégorie. Une langue est enregistrée entièrement ou pas du tout ; sans traduction, le français s'affiche.

> Les traductions en anglais, espagnol et néerlandais ont été **rédigées par Claude** et sont **à relire**. Les points en suspens sont listés dans `docs/architecture/overview.md`, section 13.

Création d'un site d'e-commerce factice sur les instruments de musique pour les 2 classes de Webdev 2026.

[Aller au journal](JOURNAL.md)

Documentation de référence :
- [Vue d'ensemble de l'architecture](docs/architecture/overview.md)
- [Schéma de la base de données](docs/architecture/database-schema.md)
- [Stack Docker de développement](docs/devops/docker-setup.md)


## Projet instruments de musique

Choix de la famille ou des sortes d'instruments :

les violons et violoncelles

## Liste des commandes claudes

- [Complètes](https://github.com/WebDevCF2m2026/Cours-Claude-Code-novembre-2026/blob/main/README.md)
- [Résumé](RESUME.md)

## Prérequis à installer

[Prérequis à installer pour le projet](PREREQUIS.md)

## Plan pour bien débuter

[Plan pour débuter](PLAN.md)

# E-Commerce Sandbox (Symfony 7.4 LTS)

**Objectif** : Présentation d'une famille d'instruments de musique les violons et violoncelles Ce dépôt contient une plateforme e-commerce factice (sandbox / démonstrateur technique) construite avec **Symfony 7.4 LTS**.
L'objectif est de produire un code de qualité production (architecture propre, typage strict, transactions ACID) tout en simulant les processus externes lourds (paiement, expédition, emails).

**Public cible** : Passionnés de musique et collectionneurs d instruments rare , vente de matériel pour violon et violoncelle .

**Langue du projet** : Ce projet se fait entièrement en français : code (commentaires, messages de validation, noms de commits), documentation, et échanges. Par contre, il sera dans un second temps mis en dans des langues étrangères [anglais, Espagnol , neerlandais]

**Stack** : Symfony 7.4 LTS --webapp | PHP 8.5 | MariaDB 11.4 | Docker en development | ImportMap | AssetMapper | Symfony UX.

**Stack Docker de dev** : 

En `WSL` sous Windows 11, utilisation d'images Docker

6 services : `nginx`, `php` (8.5-fpm), `database` (MariaDB 11.4), `phpmyadmin`, `mailer` (Mailpit), `worker` (envoi des e-mails et tâches planifiées, dont l'annulation des commandes expirées). 
- **Langage :** PHP 8.5+ (`declare(strict_types=1);` obligatoire en haut de chaque fichier PHP).
- **ORM :** Doctrine ORM 3.x (Migrations obligatoires, aucun `doctrine:schema:update --force`).
- **Front-end :** Twig + **AssetMapper** (zéro Node.js / Webpack) + **Symfony UX** (`ux-twig-component`, `ux-live-component`, `ux-turbo`).
- **Gestion des Images :** `VichUploaderBundle` + `LiipImagineBundle` pour la génération de miniatures, stockées dans `public/uploads/products/`.
- **Back-office :** `EasyAdminBundle` 5.

**Environnements** : dev (Docker local) → préproduction (GitHub CI) | La production se fera dans un second temps.

