# <Titre de l'action>

<!-- Rédigée par la session principale (jamais un sous-agent), à la fin de l'action ou de l'enchaînement.
     Date : `date +%Y-%m-%d_%H-%M` ; branche : `git branch --show-current` — obtenues au moment d'écrire. -->

- **Date** : YYYY-MM-DD HH:MM
- **Branche** : <branche courante>

## Agents intervenus

<!-- Dans l'ordre d'intervention, une ligne par passage. La session principale figure toujours. Niveau = modèle réellement utilisé (surclassement compris). -->

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | <haiku\|sonnet\|opus> | <orchestration, rédaction de la fiche> |
| <agent> | <haiku\|sonnet\|opus> | <ce qu'il a fait, résultat> |

<!-- Échecs et reprises (renvoi à l'agent d'origine, montée de niveau, passage à debogueur) : les lister ici, sinon supprimer la ligne. -->
**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

<!-- Une ligne par fichier (pas de glob), sans doublon. -->
- `chemin/fichier` — créé | modifié | supprimé

## Résumé des changements

<Ce qui a été fait, en quelques puces.>

## Raison

<Pourquoi ce changement.>

## Vérification

<Verdict de `verificateur` : OK | ÉCHEC | non exécutable (à revérifier dès que la stack existe) — ou « sans objet » si aucun code n'a été modifié.>

## Mémoire

<`.claude/MEMORY.md` mis à jour (sections touchées) — ou « inchangé ».>

## Message de commit proposé

```
<type>: <description courte en français>
```
