# ADR 0001 — Structure des catégories de vente

- **Statut** : **accepté** — option A et liste initiale validées par l'utilisateur le 2026-12-03 (proposé le même jour)
- **Date** : 2026-12-03
- **Auteur** : agent `architecte`

## Contexte

L'utilisateur a décidé le 2026-12-03 qu'il faut une entité catégorie avec « plusieurs catégories violon, violoncelle, instruments, accessoires etc. pour des ventes ». Sa liste mélange deux dimensions :

- la **famille d'instrument** (violon, violoncelle) ;
- le **type d'article** (instruments, accessoires — et, dans le métier, archets, cordes, étuis, entretien).

Le public cible (passionnés et collectionneurs) joue en général d'un seul des deux instruments : un violoncelliste cherche des cordes, un archet ou un étui **de violoncelle**. Beaucoup d'articles sont propres à une famille (cordes, archets, étuis, pique-stops, mentonnières) ; quelques-uns sont communs (produits d'entretien, accordeurs).

Contraintes techniques : catégories administrables dans EasyAdmin (étape 11), menu de navigation public (étape 6), fixtures Foundry (étape 5), traduction future (anglais, espagnol, néerlandais), CLAUDE.md §4.1 (UUIDv7 recommandé, pas d'invention de choix produit).

## Options étudiées

### Option A (recommandée) — Arbre à deux niveaux, la famille d'instrument d'abord

Une seule entité `Category` auto-référencée (`parent` nullable, `children`), profondeur maximale 2. Un produit appartient à **une seule catégorie feuille** (`ManyToOne`, obligatoire).

Liste initiale proposée (slug entre parenthèses) :

| Racine | Sous-catégories |
|--------|-----------------|
| **Violon** (`violon`) | Violons (`violons`) · Archets de violon (`archets-violon`) · Cordes de violon (`cordes-violon`) · Étuis de violon (`etuis-violon`) · Accessoires pour violon (`accessoires-violon`) — mentonnières, coussins, sourdines, chevalets |
| **Violoncelle** (`violoncelle`) | Violoncelles (`violoncelles`) · Archets de violoncelle (`archets-violoncelle`) · Cordes de violoncelle (`cordes-violoncelle`) · Housses et étuis de violoncelle (`etuis-violoncelle`) · Accessoires pour violoncelle (`accessoires-violoncelle`) — pique-stops, sourdines, chevalets |
| **Entretien et divers** (`entretien-divers`) | Colophanes (`colophanes`) · Entretien et nettoyage (`entretien-nettoyage`) · Accordeurs et métronomes (`accordeurs-metronomes`) |

Soit 3 racines et 13 sous-catégories. La liste est une donnée (fixtures, puis back-office) : elle peut évoluer sans migration.

### Option B (alternative) — Deux axes : type d'article × famille d'instrument

- `Category` **plate** pour le type d'article : Instruments, Archets, Cordes, Étuis et housses, Accessoires, Entretien.
- Une enum PHP `App\Enum\InstrumentFamily` (`violin`, `cello`) en colonne **nullable** sur `Product` (`null` = commun aux deux).
- Navigation : « Violon » / « Violoncelle » en menu principal, puis filtre par type ; ou l'inverse.

### Options écartées

- **Liste plate unique** (Violons, Violoncelles, Archets de violon, … une quinzaine d'entrées au même niveau) : simple, mais pas de regroupement pour le menu ni de page « tout pour le violon ».
- **Arbre de profondeur libre** (Gedmo Tree / nested set) : dépendance supplémentaire et complexité de requêtes injustifiées pour une quinzaine de catégories.
- **`ManyToMany` produit ↔ catégories** : un article commun pourrait être rangé sous les deux familles, mais cela complique le CRUD, les fixtures et les requêtes ; le cas est couvert par la racine « Entretien et divers ».
- **Catégories en enum PHP** : non administrables depuis EasyAdmin, non traduisibles en base.

## Décision

**Option A**, acceptée par l'utilisateur avec la liste initiale telle quelle. Raisons :

1. Elle correspond à la façon dont le public cible cherche : par instrument d'abord.
2. Une seule entité, une seule relation `ManyToOne` : EasyAdmin, fixtures et requêtes restent simples (page racine = produits des enfants, `WHERE c.parent = :racine`).
3. Elle reprend tels quels les termes de l'utilisateur (violon, violoncelle, instruments, accessoires).
4. Elle est évolutive : si une vue transversale (« tous les archets », « tous les instruments de collection ») devient nécessaire, on ajoute un second axe (enum sur `Product`, option B) sans casser l'arbre.

Règles associées : profondeur ≤ 2 ; produit rattaché uniquement à une feuille ; `slug` unique, utilisé dans l'URL `/categorie/{slug}` ; `position` pour l'ordre du menu ; FK `parent` et `product.category` en `ON DELETE RESTRICT` ; identifiant UUIDv7 (homogénéité avec les autres entités, voir ADR 0002).

## Conséquences

- **Positives** : modèle simple, menu à deux niveaux immédiat, catégories modifiables dans le back-office sans migration.
- **Négatives** : certains libellés se répètent (« Archets de violon » / « Archets de violoncelle ») ; aucune page « tous les instruments » ni « tous les archets » sans requête spécifique ; un article réellement commun doit aller dans « Entretien et divers ».
- **À prévoir** : validateur de profondeur et de feuille ; fixtures de la liste initiale (étape 5, `testeur`) ; traduction de `name`, `slug` et `description` (plus tard).
- **Évolution possible** : si une vue transversale devient nécessaire, ajouter l'enum `InstrumentFamily` (option B) sur `Product` sans modifier l'arbre.
