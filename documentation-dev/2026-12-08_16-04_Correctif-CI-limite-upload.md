# Correctif de la CI : limite d'upload PHP

- **Date** : 2026-12-08 16:04
- **Branche** : feature_14_ci_github

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | suivi de la première exécution de la CI (API GitHub publique), diagnostic à partir de la sortie PHPUnit fournie par l'utilisateur, reproduction locale, correctif d'une ligne dans `ci.yml`, fiche |

**Échecs et reprises** : la première exécution de la CI (run `48087966409`, commit `6738497`) a échoué. Le job « Images de production » était vert ; dans le job « Lints, migrations, analyse et tests », toutes les étapes passaient sauf PHPUnit (530 tests sur 531 OK).

## Fichier(s) modifié(s)

- `.github/workflows/ci.yml` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-08_16-04_Correctif-CI-limite-upload.md` — créé

## Résumé des changements

- Le test en échec était `ProductCrudTest::testImageDePlusDeDeuxMegaOctetsEstRefusee`. Il attendait le message du validateur (« L'image est trop volumineuse »), mais a reçu celui de PHP (« Le fichier est trop volumineux… 2 MB »).
- Cause : sur GitHub, `setup-php` garde la valeur par défaut de PHP (`upload_max_filesize = 2M`). PHP refuse donc lui-même le fichier de 2,2 Mo avant le validateur de `ProductImage`. En Docker, `dev.ini` fixe 8M et `prod.ini` 4M.
- Correctif : `ini-values` de `setup-php` aligné sur `prod.ini` (`upload_max_filesize=4M`, `post_max_size=24M`). L'application n'est pas modifiée.

## Raison

La CI doit tourner avec les mêmes limites PHP que la préproduction.

## Vérification

- Reproduction locale du test seul : avec `-d upload_max_filesize=2M`, il échoue avec le même message que la CI ; avec 4M, il passe (1 test, 4 assertions). Le YAML de `ci.yml` est valide.
- `verificateur` n'a pas été lancé : seule la configuration de la CI change, et le test concerné a été rejoué. Le vrai contrôle sera la prochaine exécution de la CI après le push.

## Mémoire

`.claude/MEMORY.md` : « À faire » (premier push de la CI).

## Message de commit proposé

```
ci: aligner les limites d'upload PHP de la CI sur la préproduction (4M / 24M)
```
