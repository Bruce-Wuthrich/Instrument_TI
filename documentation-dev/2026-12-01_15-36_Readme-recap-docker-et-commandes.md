# Récapitulatif Docker et commandes en tête du README

- **Date** : 2026-12-01 15:36
- **Branche** : feature_04_install_symfony

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (claude-opus-5-5) | orchestration, relecture du README, rédaction de la fiche |
| redacteur-docs | haiku | ajout du bloc « Récapitulatif technique » en tête de `README.md` — terminé |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `README.md` — modifié

## Résumé des changements

- Bloc « Récapitulatif technique » inséré entre le titre et le contenu existant (aucune ligne existante supprimée ni réécrite).
- Tableau des images Docker avec liens (Docker Hub / GitHub), tags repris de `compose.yaml` et `docker/php/Dockerfile` : `nginx:1.27-alpine`, `php:8.5-fpm`, `composer:2`, `ghcr.io/mlocati/php-extension-installer:latest`, `mariadb:11.4`, `phpmyadmin:5`, `axllent/mailpit:latest` ; signalement des tags non figés.
- URL d'accès local (8000, 8080, 8025).
- Commandes par thème : Docker (avec avertissement sur `down -v`), exécution depuis Windows via WSL et contournement `DOCKER_CONFIG`, PHP / Composer, Symfony Console, tests PHPUnit, client MariaDB. `doctrine:fixtures:load` et `workflow:dump` marquées « à venir » (paquets absents de `composer.json`).

## Raison

Demande de l'utilisateur : disposer en haut du README d'un récapitulatif des images Docker et des commandes disponibles.

## Vérification

Sans objet (documentation uniquement). Contenu relu par la session principale contre `compose.yaml`, `docker/php/Dockerfile` et `composer.json`.

## Mémoire

Inchangé.

## Message de commit proposé

```
docs: ajouter en tête du README le récapitulatif des images Docker et des commandes
```
