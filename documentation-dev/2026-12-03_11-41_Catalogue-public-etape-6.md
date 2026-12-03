# Catalogue public (étape 6)

- **Date** : 2026-12-03 11:41
- **Branche** : feature_08_catalogue

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Orchestration, rédaction de la fiche, mise à jour du plan et de la mémoire |
| dev-symfony | sonnet | Layout, accueil, catalogue filtré et paginé, fiche produit, filtre `price`, miniatures Liip, 17 tests : OK |
| verificateur | haiku | Verdict OK |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `assets/app.js` — modifié
- `assets/styles/app.css` — modifié
- `assets/images/placeholder.svg` — créé
- `config/packages/liip_imagine.yaml` — modifié
- `src/Controller/HomeController.php` — créé
- `src/Controller/CatalogueController.php` — créé
- `src/Controller/ProductController.php` — créé
- `src/Dto/CatalogueQuery.php` — créé
- `src/Dto/ProductPage.php` — créé
- `src/Enum/ProductSort.php` — créé
- `src/Repository/ProductRepository.php` — modifié
- `src/Repository/CategoryRepository.php` — modifié
- `src/Service/PriceFormatter.php` — créé
- `src/Twig/PriceExtension.php` — créé
- `src/Twig/NavigationExtension.php` — créé
- `templates/base.html.twig` — modifié
- `templates/home/index.html.twig` — créé
- `templates/catalogue/index.html.twig` — créé
- `templates/product/show.html.twig` — créé
- `templates/_partials/product_card.html.twig` — créé
- `templates/_partials/product_image.html.twig` — créé
- `tests/Controller/CatalogueTest.php` — créé
- `tests/Service/PriceFormatterTest.php` — créé
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- **Routes** :
  - `GET /` : accueil ;
  - `GET /catalogue` ;
  - `GET /catalogue/{slug}` : une racine inclut ses sous-catégories ;
  - `GET /produit/{id}` : UUID, `Requirement::UUID`.
- **Filtres et tri** : DTO `readonly` `CatalogueQuery` via `#[MapQueryString]` (`page`, `sort` = newest / price_asc / price_desc, `rare`). Une requête invalide renvoie 400. Pagination de 12 produits par page avec le `Paginator` Doctrine.
- **Fiche produit** : `#[MapEntity(expr: 'repository.findOnePublished(id)')]`, avec une 404 si le produit est absent ou non publié. Elle affiche la galerie, le stock et les champs « collection ».
- **Prix** : filtre Twig `price` basé sur `PriceFormatter`, en calcul 100 % entier (`intdiv` et modulo), sans `float`.
- **Navigation par catégories** : fonction Twig `nav_categories()`, en une seule requête. Les emplacements réservés au compte et au panier sont vides pour l'instant.
- **LiipImagine** :
  - filtres `product_thumb` (400×300) et `product_large` (900×900), driver `gd` ;
  - visuel de repli `placeholder.svg` ;
  - `twig.mode: lazy`, qui fait disparaître les dépréciations.
- Contrôleurs maigres : tout le Doctrine est dans les repositories. Aucun JavaScript ajouté.

## Raison

Étape 6 de `PLAN.md` : catalogue public consultable avant l'authentification et le panier.

## Vérification

`verificateur` : OK.
- `lint:container` (dev et prod, sans dépréciation), `lint:twig`, `lint:yaml`, `composer validate` et `doctrine:schema:validate` passent.
- PHPUnit : 48 tests et 625 assertions.
- La base de dev contient toujours 52 produits avant et après PHPUnit.
- Codes HTTP conformes : `/`, `/catalogue`, `/catalogue/violon` et une fiche produit répondent 200 ; `?sort=zzz` répond 400 ; `/produit/abc` répond 404.
- Contrôles statiques : aucun `float`, aucune division par 100, aucune requête Doctrine dans les contrôleurs, aucun `fetch()`.

Réserve : le comportement en environnement prod n'a pas été testé à l'exécution, seul `lint:container --env=prod` l'a été.

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise » et « À faire » (Liip fait ; traductions `|trans` et accessibilité du menu ajoutées).

## Message de commit proposé

```
feat: catalogue public (accueil, liste filtrée, fiche produit, miniatures Liip)
```
