# Authentification, audit de sécurité et durcissement (étape 7)

- **Date** : 2026-12-03 12:07
- **Branche** : feature_09_inscription

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | Orchestration, arbitrage des constats d'audit, recueil des décisions de l'utilisateur (APP_SECRET, M3/M4, panier), rédaction de la fiche, mise à jour du plan et de la mémoire |
| dev-symfony | sonnet | Connexion, déconnexion, inscription, `/compte`, contrôle d'accès, 15 tests : OK |
| auditeur-securite | opus | Audit : 0 critique, 0 élevé, 5 moyens, 4 faibles, 5 infos ; non bloquant |
| dev-symfony | sonnet | Correctifs M1, F1, F3 et F4, 7 tests supplémentaires, suppression du compte d'audit en base de dev : OK |
| devops | sonnet | Correctifs M3 (en-têtes nginx, CSP) et M4 (ports sur 127.0.0.1) ; accès depuis Windows vérifié : OK |
| verificateur | haiku | Verdict OK |

**Échecs et reprises** :
- Aucun échec de `verificateur`.
- `dev-symfony` a corrigé lui-même deux lints échoués au premier passage : l'option `logout.methods` n'existe pas en 7.4, et un test Twig `instanceof` était inconnu.

## Fichier(s) modifié(s)

- `src/Controller/SecurityController.php` — créé
- `src/Controller/RegistrationController.php` — créé
- `src/Controller/AccountController.php` — créé
- `src/Dto/RegistrationData.php` — créé
- `src/Form/RegistrationFormType.php` — créé
- `src/Service/UserRegistration.php` — créé
- `src/Service/EmailAlreadyUsedException.php` — créé
- `src/EventListener/RegistrationRateLimitListener.php` — créé
- `src/EventListener/LoginTimingListener.php` — créé
- `src/EventListener/LogoutRefusedListener.php` — créé
- `templates/security/login.html.twig` — créé
- `templates/security/register.html.twig` — créé
- `templates/security/too_many_registrations.html.twig` — créé
- `templates/account/index.html.twig` — créé
- `templates/base.html.twig` — modifié
- `assets/styles/app.css` — modifié
- `config/packages/security.yaml` — modifié
- `config/packages/rate_limiter.yaml` — créé
- `config/packages/translation.yaml` — modifié
- `config/reference.php` — modifié
- `composer.json` — modifié
- `composer.lock` — modifié
- `tests/Controller/SecurityTest.php` — créé
- `compose.yaml` — modifié
- `docker/nginx/default.conf` — modifié
- `docker/php/dev.ini` — modifié
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

### Authentification

- **Routes** :
  - `/connexion` : `form_login`, CSRF, message d'erreur générique ;
  - `/deconnexion` : formulaire POST avec jeton CSRF ;
  - `/inscription` : formulaire sur DTO, mot de passe saisi deux fois ;
  - `/compte` : réservé à `ROLE_USER`.
- **Accès** : `access_control` réserve `^/admin` à `ROLE_ADMIN` et `^/compte` à `ROLE_USER`. Un admin a aussi les droits d'un client (`role_hierarchy`).
- **Inscription** : la logique est dans `UserRegistration`. Elle donne le rôle `ROLE_USER`, hache le mot de passe (bcrypt de coût 13 en prod) et connecte l'utilisateur automatiquement avec régénération de session. L'email est normalisé.
- **Mot de passe** : longueur minimale 10, `PasswordStrength` MEDIUM, `NotCompromisedPassword` (`skipOnError`).
- **Choix de sécurité** :
  - pas de remember_me ;
  - `login_throttling` à 5 échecs par minute, avec `symfony/rate-limiter` ajouté.

### Correctifs de l'audit

- **M1 : énumération des comptes.**
  - Inscription limitée à 5 par heure et par IP (429), via un écouteur.
  - Hachage factice quand l'email est inconnu : le temps de connexion passe de 0,04 s à 0,44 s, identique à celui d'un email connu.
- **F1 : inscriptions simultanées.** Une violation de la contrainte d'unicité donne une erreur de formulaire, plus d'erreur 500.
- **F3 : locale.** Langue par défaut `fr` : les messages de validation et de sécurité sont en français.
- **F4 : déconnexion refusée.** Elle redirige vers l'accueil avec un message flash.
- **M3 : en-têtes HTTP.**
  - nginx ajoute `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy` et une CSP `frame-ancestors`/`object-src`/`base-uri`/`form-action`, au niveau `server` donc sur toutes les réponses.
  - La CSP des scripts est en `Report-Only`.
  - `X-Powered-By` est masqué.
- **M4 : ports.** Ports Docker publiés sur 127.0.0.1, toujours accessibles depuis Windows.
- **M5 : `APP_SECRET`.** Régénéré par l'utilisateur.

### Reporté

- **Avant la préproduction** : M2 et F2, CSP avec nonces, HSTS (voir « À faire » de la mémoire).
- **Infos de l'audit** :
  - I2 : contrôle d'accès des futures routes ;
  - I3 : vérifier que le cache prod se construit sans les dépendances de dev.

### Effets de bord

- Compte `audit-secu-1@example.test` créé par l'audit dans la base de dev, puis supprimé.

## Raison

Étape 7 de `PLAN.md`, avec le passage obligatoire de `auditeur-securite` (CLAUDE.md §4.5).

## Vérification

`verificateur` : OK.
- `lint:container` (dev et prod), `lint:twig`, `lint:yaml`, `composer validate`, `doctrine:schema:validate` et `docker compose config` passent.
- PHPUnit : 70 tests et 703 assertions.
- La base de dev contient 52 produits avant et après les tests.
- Codes HTTP conformes, en-têtes de sécurité présents, aucun `X-Powered-By`.
- Les ports sont publiés uniquement sur 127.0.0.1.

## Mémoire

`.claude/MEMORY.md` mis à jour :
- « Point de reprise » ;
- « À faire » : `APP_SECRET` coché ; préproduction, mot de passe oublié et contrôles d'accès futurs ajoutés ;
- « Décisions » : authentification ; panier ouvert à tous, avec connexion pour commander.

## Message de commit proposé

```
feat: authentification (connexion, inscription, compte) durcie après audit, en-têtes nginx et ports locaux
```
