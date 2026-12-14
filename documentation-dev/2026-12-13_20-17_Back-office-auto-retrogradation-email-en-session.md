# Back-office : une auto-rétrogradation refusée ne laisse plus l'email soumis dans la session

- **Date** : 2026-12-13 20:17
- **Branche** : feature_19_modification_profil

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | Reproduction du bug par une sonde HTTP, correctif, test de non-régression, vérifications ciblées (PHPStan, CS-Fixer, linters, tests), fiche |

**Échecs et reprises** :
- Première exécution du nouveau test : 1 échec dû à l'assertion elle-même. L'option `trim` du formulaire rogne la saisie réaffichée ; l'attente a été corrigée, pas le code.
- Une erreur PHPStan dans le test (`SessionInterface::getFlashBag()`), corrigée.

## Fichier(s) modifié(s)

- `src/Controller/Admin/UserCrudController.php` — modifié
- `tests/Admin/UserCrudAutoRetrogradationTest.php` — créé
- `documentation-dev/2026-12-13_20-17_Back-office-auto-retrogradation-email-en-session.md` — créé

## Résumé des changements

- **Bug signalé par la revue indépendante (gravité moyenne).** Dans `updateEntity()`, l'email soumis était normalisé sur l'entité `User` gérée avant la garde contre l'auto-rétrogradation, et le refus retournait sans restaurer l'entité.
- **Constat en reproduisant le bug.** Par le vrai formulaire, c'est la contrainte du champ `roles` qui refuse (422), avant `updateEntity()`. Mais EasyAdmin a déjà écrit la saisie sur l'entité, qui est l'utilisateur du jeton. Résultat de la sonde : le jeton portait `Pirate@Bo.Test` et la requête suivante redirigeait vers `/fr/connexion` (administrateur déconnecté).
- **Correctif dans `updateEntity()`** : la normalisation de l'email est déplacée après la garde, et le refus appelle `$entityManager->refresh($entityInstance)` avant de retourner.
- **Correctif dans `edit()`** (surcharge) : après un POST refusé par la validation (retour `KeyValueStore`, sans redirection), l'entité `User` éditée est rechargée depuis la base. Le formulaire réaffiché garde la saisie et les erreurs, car il porte ses propres données.
- **Test de non-régression** :
  - chemin HTTP réel : 422 et message affiché ; email et rôles inchangés en base ; utilisateur du jeton avec l'email original ; requête suivante authentifiée (200) avec l'email original ;
  - garde de `updateEntity()` appelée directement : entité et jeton restaurés, y compris après `serialize`/`unserialize` ; flash `danger` ; un `flush` ultérieur n'écrit rien.
- Les deux tests échouent quand les `refresh()` sont neutralisés (vérifié, fichier restauré à l'identique ensuite).

## Raison

Sans ce correctif, une modification refusée gardait l'email soumis sur l'entité du jeton. Cet email, jamais enregistré, était alors sérialisé dans la session de l'administrateur, qui était déconnecté à la requête suivante.

## Vérification

`verificateur` n'a pas été relancé ; vérifications ciblées faites par la session principale, à la demande de l'utilisateur :
- PHPUnit ciblé (`UserCrudAutoRetrogradationTest`, `UserCrudTest`, `AdminAccessTest`, `DurcissementAdminTest`, `AccountSessionsTest`, `SecurityTest`) : OK (103 tests, 359 assertions) ;
- PHPStan : `[OK] No errors` ; php-cs-fixer : `Found 0 of 273 files that can be fixed` ;
- lint:container, lint:twig (38), lint:yaml (45), lint:translations : OK ; `git diff --check` : code 0.

La suite complète est à relancer (par `verificateur`) avant le commit.

## Mémoire

Inchangé.

## Message de commit proposé

```
fix(admin): ne pas laisser l'email soumis sur l'utilisateur du jeton après une auto-rétrogradation refusée
```
