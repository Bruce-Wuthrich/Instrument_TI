# Mise à jour de CLAUDE.md et synchronisation de la mémoire projet

- **Date** : 2026-12-01 14:14
- **Branche** : feature_01

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Revue `/init` de `CLAUDE.md`, application des améliorations, mise à jour de `MEMORY.md`, rédaction de la fiche |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `CLAUDE.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-01_14-14_Mise-a-jour-claude-md-et-memoire.md` — créé

## Résumé des changements

- `CLAUDE.md` §1 : référence au cahier des charges et à `PLAN.md` comme sources de vérité ; choix du stagiaire dans `README.md`.
- `CLAUDE.md` §2.1 : exécution des commandes Docker / Git via `wsl -d Ubuntu-22.04 --cd ...` lorsque Claude Code tourne côté Windows (commande testée : Compose v5.8.1).
- `CLAUDE.md` §4.1 : entités minimales, catégorie d'instrument à décider.
- `CLAUDE.md` §4.5 (nouveau) : règles de sécurité issues du cahier des charges.
- `MEMORY.md` : choix du `README.md` (violons et violoncelles, public cible, langues) déplacés de « Points ouverts » vers « Décisions » ; « Point de reprise » corrigé (il décrivait le dépôt de référence : branche `feature/04-update-doc`, fiches absentes de ce fork).

## Raison

`MEMORY.md`, chargé à chaque session, indiquait « à définir — ne pas inventer » pour des choix déjà faits dans le `README.md`, ce qui aurait bloqué l'étape 4. Le cahier des charges et ses exigences de sécurité n'étaient pas référencés dans `CLAUDE.md`.

## Vérification

Sans objet (documentation uniquement).

## Mémoire

`.claude/MEMORY.md` mis à jour : « Point de reprise », « Décisions », « Points ouverts ».

## Message de commit proposé

```
docs: compléter CLAUDE.md (cahier des charges, WSL, sécurité) et synchroniser la mémoire avec les choix du README
```
