# Installation des bundles de la stack (étape 3)

- **Date** : 2026-12-03 10:16
- **Branche** : feature_04_install_symfony

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Orchestration, contrôle de `git status`, rédaction de la fiche, mise à jour de la mémoire et du plan |
| dev-symfony | sonnet | Installation des paquets via Composer dans le conteneur `php`, configuration manuelle de Vich et Liip : OK |
| verificateur | haiku | Lints, PHPUnit et `composer validate` OK ; ÉCHEC partiel : `strict_types` absent de `AppFixtures.php` et `AppStory.php` |
| dev-symfony | sonnet | Ajout de `declare(strict_types=1);` dans les deux gabarits : OK |
| verificateur | haiku | ÉCHEC partiel : `strict_types` absent de `src/Kernel.php` (squelette) |
| dev-symfony | sonnet | Ajout de `declare(strict_types=1);` dans `src/Kernel.php` : OK |
| verificateur | haiku | Verdict final OK |

**Échecs et reprises** : deux renvois à `dev-symfony` après `verificateur` (règle `strict_types` de CLAUDE.md §2.2). Aucune montée de niveau.

## Fichier(s) modifié(s)

- `composer.json` — modifié
- `composer.lock` — modifié
- `symfony.lock` — modifié
- `config/bundles.php` — modifié
- `config/reference.php` — modifié
- `importmap.php` — modifié
- `assets/controllers.json` — modifié
- `phpunit.dist.xml` — modifié (extension `FoundryExtension`, recette Foundry)
- `src/Kernel.php` — modifié
- `config/packages/twig_component.yaml` — créé
- `config/packages/workflow.yaml` — créé
- `config/packages/zenstruck_foundry.yaml` — créé
- `config/packages/vich_uploader.yaml` — créé
- `config/packages/liip_imagine.yaml` — créé
- `config/routes/easyadmin.yaml` — créé
- `config/routes/ux_live_component.yaml` — créé
- `config/routes/liip_imagine.yaml` — créé
- `src/DataFixtures/AppFixtures.php` — créé
- `src/Story/AppStory.php` — créé
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Versions installées :
  - vich/uploader-bundle 3.0.0
  - liip/imagine-bundle 2.19.0
  - easycorp/easyadmin-bundle 5.10.4
  - symfony/ux-twig-component 3.8.0
  - symfony/ux-live-component 3.8.1
  - symfony/ux-turbo 3.8.0 (déjà présent)
  - symfony/workflow 7.4.24
  - en dev : doctrine/doctrine-fixtures-bundle 4.3.1 et zenstruck/foundry 2.17.1
- Flex a ignoré les recettes contrib de Vich et Liip. Les deux bundles ont donc été enregistrés et configurés à la main :
  - Vich : `db_driver: orm`, aucun mapping ;
  - Liip : driver `gd` explicite, aucun filtre, route du bundle importée.
- Configuration minimale : aucune entité, aucun workflow défini (`workflows: null`), aucun Dashboard EasyAdmin (donc pas encore de route `/admin`).
- Composer a été lancé avec `COMPOSER_CACHE_DIR=/tmp/composer-cache`, car le volume `composer_cache` appartient à root.
- `declare(strict_types=1);` a été ajouté dans `src/Kernel.php` et dans les deux gabarits générés par les recettes.

## Raison

Étape 3 de `PLAN.md` : préparer la stack applicative avant le modèle de données (étape 4).

## Vérification

`verificateur` : OK après deux reprises.
- `lint:container`, `lint:twig`, `lint:yaml` (32 fichiers), PHPUnit (aucun test) et `composer validate` passent.
- `strict_types` est présent dans les 3 fichiers PHP de `src/`.
- Les routes `liip_imagine_filter*` et `ux_live_component` sont présentes.

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise », « À faire » (bundles cochés) et « Points ouverts » (Imagick tranché : GD).

## Message de commit proposé

```
feat: installe Vich, Liip, EasyAdmin 5, UX Twig/Live Component, Workflow, fixtures et Foundry
```
