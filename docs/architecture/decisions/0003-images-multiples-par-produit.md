# ADR 0003 — Plusieurs images par produit

- **Statut** : accepté
- **Date** : 2026-12-03
- **Auteur** : agent `architecte`

## Contexte

CLAUDE.md §4.1 prévoit un champ `imageFilename` (VARCHAR(255)) sur `Product`, fichiers dans `public/uploads/products/`, jamais de BLOB. Le 2026-12-03, l'utilisateur a demandé **plusieurs images par produit** : un instrument de collection se présente sous plusieurs angles (table, fond, volute, étiquette). `OrderItem` doit copier une image (`productImage`) au moment de l'achat.

## Décision

- Nouvelle entité **`ProductImage`** (UUIDv7) : `product` (`ManyToOne`, `ON DELETE CASCADE`), **`imageFilename` VARCHAR(255)**, `imageFile` (Vich, non mappé), `altText` nullable, `position` (smallint), `updatedAt`.
- `Product` porte `images` (`OneToMany`, `cascade: persist, remove`, `orphanRemoval`, tri par `position`, 10 au plus) et **n'a plus de colonne `image_filename`**.
- **Image principale = image de position la plus basse** (`Product::getMainImage()`), sans clé étrangère supplémentaire.
- Le mapping Vich `product_image` (SmartUniqueNamer, `public/uploads/products/`) s'applique à `ProductImage`.
- `OrderItem.productImage` copie le `imageFilename` de l'image principale au moment de l'achat (`null` si aucune image).

### Écart par rapport à CLAUDE.md §4.1

La lettre de la règle (« `imageFilename` sur `Product` ») n'est plus respectée, mais son intention l'est entièrement : seul un nom de fichier VARCHAR(255) est stocké, aucun BLOB, fichiers dans `public/uploads/products/`, servis par `nginx`. Le champ `imageFilename` existe toujours, sur `ProductImage`. CLAUDE.md §4.1 gagnerait à mentionner `ProductImage` (mise à jour à faire par la session principale ou l'utilisateur).

## Alternatives écartées

- **`imageFilename` principal sur `Product` + galerie séparée** : deux mappings Vich, deux chemins d'upload dans EasyAdmin, et une image principale qui peut diverger de la galerie.
- **Clé `mainImage` sur `Product`** (FK vers `ProductImage`) : dépendance circulaire entre deux tables (ordre d'insertion, suppression), pour un gain nul par rapport à la position.
- **Colonne JSON de noms de fichiers** : incompatible avec Vich (un fichier par champ), pas de texte alternatif ni d'ordre propre.
- **Archivage physique des images des commandes** : complexité disproportionnée pour une sandbox ; l'affichage d'une commande tolère une image absente.

## Conséquences

- EasyAdmin (étape 11) : `CollectionField` sur `images` avec un formulaire d'entrée `VichImageType`, ordre par `position`.
- Fixtures (étape 5) : une factory `ProductImageFactory` ; les fichiers de démo sont copiés dans `public/uploads/products/`.
- Catalogue (étape 6) : liste avec l'image principale, page détail avec la galerie, miniatures LiipImagine inchangées (même dossier).
- Requêtes catalogue : joindre / précharger les images pour éviter le N+1.
