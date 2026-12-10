#!/usr/bin/env bash
# Vérifie qu'aucune clé de traduction publique ne manque en fr, en, es, nl (domaines messages et validators).
#
# `debug:translation --only-missing` rend le code 65 dès qu'une clé manque. Deux familles de clés
# manquantes sont voulues et ne doivent pas faire échouer la CI :
#   - `validation.admin.*` : messages du back-office, en français seulement (translations/admin/,
#     domaine validators, choix du 2026-12-10, ADR 0006) ;
#   - les clés EasyAdmin du vendor (domaine EasyAdminBundle) : non vérifiées ici, car seuls les
#     domaines `messages` et `validators` sont passés à la commande.
# Toute autre clé manquante fait échouer le script (code 1).
set -uo pipefail

PHP_CMD="${PHP_CMD:-php}"
EXCLUSION='^validation\.admin\.'
echec=0

for locale in fr en es nl; do
  for domaine in messages validators; do
    sortie="$("$PHP_CMD" bin/console debug:translation "$locale" --only-missing --domain="$domaine" --no-ansi 2>&1)"
    code=$?
    # 0 = rien ne manque, 65 = des clés manquent (à filtrer) ; tout autre code est une vraie erreur
    if [ "$code" -ne 0 ] && [ "$code" -ne 65 ]; then
      echo "ERREUR ($locale / $domaine) : la commande a échoué (code $code)" >&2
      echo "$sortie" >&2
      echec=1
      continue
    fi
    # Lignes du tableau : « missing  <domaine>  <clé>  ... » ; on garde la clé, sans les exclusions voulues
    manquantes="$(awk '$1 == "missing" { print $3 }' <<<"$sortie" | grep -Ev "$EXCLUSION" || true)"
    if [ -n "$manquantes" ]; then
      echo "Clés manquantes en $locale (domaine $domaine) :" >&2
      sed 's/^/  - /' <<<"$manquantes" >&2
      echec=1
    else
      echo "OK : $locale / $domaine"
    fi
  done
done

exit "$echec"
