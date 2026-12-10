# Traduction, lot 8 : audit de sécurité ciblé (ADR 0006)

- **Date** : 2026-12-10 18:01
- **Branche** : feature_15_translate

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | lancement de l'audit, rédaction de la fiche, mise à jour de la mémoire |
| auditeur-securite | opus (Claude Opus 5.5) | audit en lecture seule des lots 1 à 6 (ADR 0006 §lot 8) : 0 critique, 0 élevée, 1 moyenne, 3 basses, 5 informations |

**Échecs et reprises** : aucun. Le lot 7 (tests i18n) n'a pas été fait avant l'audit, à la demande de l'utilisateur (« lance le lot 8 »).

## Fichier(s) modifié(s)

- `documentation-dev/2026-12-10_18-01_Traduction-lot8-audit-securite.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

Aucun code modifié. Méthode : lecture de l'ADR, `git diff main..HEAD` et `git diff HEAD`, `debug:router`, `debug:config security`, `composer audit` (0 vulnérabilité), environ 80 requêtes curl.

Constats :
- **M1 (moyenne)** — `src/Controller/CatalogueController.php:50-54` : la 301 des slugs recopie toute la chaîne de requête. `?_locale=xx` provoque une 500 (déclenchable par un anonyme, journalisée en CRITICAL en prod) ; `?_locale=nl` redirige vers une autre langue (puis 404) ; `?_fragment=x` ajoute un fragment. Pas de redirection hors du site. Correctif : ne recopier que `sort`, `page`, `rare`, forcer `_locale` ; test avec `?_locale=xx`.
- **B1 (basse)** — `config/packages/security.yaml:52` : `access_control` par liste fermée de routes ; une future route protégée ne serait pas couverte (seconde barrière `#[IsGranted]` aujourd'hui). Correctif : préfixes (`^app_(account|checkout|order_|fake_payment)`) + test qui parcourt le routeur.
- **B2 (basse)** — `src/Service/Payment/PaymentProcessor.php:47` : le motif d'une passerelle sert de clé ICU ; risque futur avec Stripe. Correctif : liste blanche de clés, sinon clé générique avec `{reason}`. À traiter avec le chantier Stripe (M3).
- **B3 (basse)** — `src/I18n/AlternateUrlGenerator.php:46-47`, `templates/base.html.twig:9` : sélecteur de langue et `hreflang` recopient toute la chaîne de requête (pas de XSS ; contenu dupliqué pour les moteurs ; `Host` recopié en dev, bloqué en prod par `trusted_hosts`). Correctif : paramètres connus seulement, pas de chaîne de requête dans `hreflang`.
- **Informations** : I1 pas de verrou optimiste sur `Category` (conforme à l'ADR) ; I2 unicité inter-langues des slugs en validation seulement ; I3 301 permanentes (cache navigateur) ; I4 `PaymentProcessor.php:66` hors `BlockerMessageFactory` (sans effet aujourd'hui) ; I5 `_target_path` de la connexion non vérifié de bout en bout (connexion de `client@instruments.test` / `password` refusée sur la base de dev) : à couvrir par un test.

Jugés sains : `access_control` dans les 4 langues et variantes d'URL, racine `/` (redirection relative, `Vary`), résolution des slugs, anciennes URL en 404, locales bornées partout, échappement Twig et paramètres ICU, back-office à onglets (CSRF, champs non mappés, tout ou rien, verrou), migration, cache HTTP, dépendances.

## Raison

Lot 8 de l'ADR 0006 : audit recommandé avant de clore la traduction (access_control par route, absence de redirection ouverte, pas de contournement sans préfixe, locales bornées).

## Vérification

Sans objet (aucun code modifié).

## Mémoire

`.claude/MEMORY.md` : Point de reprise et Points ouverts (constats M1, B1, B2, B3, I5).

## Message de commit proposé

```
docs(i18n): audit de sécurité du lot 8 (ADR 0006)
```
