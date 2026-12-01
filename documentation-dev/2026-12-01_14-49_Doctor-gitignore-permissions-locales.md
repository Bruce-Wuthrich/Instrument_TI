# Diagnostic /doctor : exclusion des réglages locaux Claude Code

- **Date** : 2026-12-01 14:49
- **Branche** : feature_02

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Diagnostic `/doctor` (lecture seule), application des deux correctifs validés, rédaction de la fiche |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `.gitignore` — modifié
- `documentation-dev/2026-12-01_14-49_Doctor-gitignore-permissions-locales.md` — créé

(`.claude/settings.local.json` a aussi été modifié, mais il est désormais ignoré par Git et ne fait pas partie du commit.)

## Résumé des changements

- `.gitignore` : ajout de `.claude/settings.local.json` (réglages de permissions propres à chaque poste).
- `.claude/settings.local.json` (local, non versionné) : retrait de la règle `Read(//c/Users/WEBDEV/**)`, qui autorisait la lecture sans confirmation de tout le dossier personnel Windows, fichier d'identifiants Claude compris.
- Diagnostic : installation native 2.1.333 à jour, réglages lisibles, 10 agents valides, aucun hook, aucun refus de permission.

## Raison

Le fichier n'était exclu que par l'ignore global de Git côté Windows : depuis WSL, il apparaissait non suivi et aurait pu être committé par un `git add .`. La règle de lecture était bien plus large que nécessaire.

## Vérification

Sans objet (aucun code applicatif). Contrôle : `git check-ignore -v .claude/settings.local.json` depuis WSL renvoie bien `.gitignore:5`.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » mis à jour (branche `feature_02`).

## Message de commit proposé

```
chore: ignorer .claude/settings.local.json (réglages locaux de Claude Code)
```
