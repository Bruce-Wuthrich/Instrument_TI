# TP-WEB2026-Symfony-With-Claude


### Accès locaux

- Site Symfony (via Nginx) : http://localhost:8000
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

Prérequis des tests (une seule fois) : la base `app_test` doit exister et l'utilisateur `app` doit y avoir tous les droits.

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

5 services : `nginx`, `php` (8.5-fpm), `database` (MariaDB 11.4), `phpmyadmin`, `mailer` (Mailpit). 
- **Langage :** PHP 8.5+ (`declare(strict_types=1);` obligatoire en haut de chaque fichier PHP).
- **ORM :** Doctrine ORM 3.x (Migrations obligatoires, aucun `doctrine:schema:update --force`).
- **Front-end :** Twig + **AssetMapper** (zéro Node.js / Webpack) + **Symfony UX** (`ux-twig-component`, `ux-live-component`, `ux-turbo`).
- **Gestion des Images :** `VichUploaderBundle` + `LiipImagineBundle` pour la génération de miniatures, stockées dans `public/uploads/products/`.
- **Back-office :** `EasyAdminBundle` 5.

**Environnements** : dev (Docker local) → préproduction (GitHub CI) | La production se fera dans un second temps.

