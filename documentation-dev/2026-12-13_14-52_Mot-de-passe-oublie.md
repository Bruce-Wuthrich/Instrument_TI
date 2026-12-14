# Mot de passe oublié (ADR 0008)

- **Date** : 2026-12-13 14:52
- **Branche** : feature_18_mot_de_passe_oublie

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | plan en lecture seule, préparation du worktree (`.env.local` avec un nouvel `APP_SECRET`, `composer install`, redémarrage du worker), orchestration, diagnostic et arrêt du PHPUnit bloqué, phrase `APP_SECRET` dans `vps-preprod.md`, fiche et mémoire |
| architecte | opus | ADR 0008 (bundle v1.26.1, 8 choix de l'utilisateur, ajouts : `PublicUrlGenerator`, limiteur `password_reset_submit`, clé hachée du limiteur par email) ; décision ajoutée à `MEMORY.md` |
| dev-symfony | sonnet | implémentation complète hors migration et hors nouveaux tests ; lints, PHPStan 0, CS-Fixer 0 |
| migrations | sonnet | `Version20261213131917` (table `reset_password_request`, FK CASCADE), appliquée en dev et en test, schéma validé, worker redémarré |
| testeur | sonnet | 8 nouveaux fichiers de tests + 2 tests dans `UserCommandsTest` ; 1 bug de production trouvé (mot de passe vide → 500) |
| auditeur-securite | opus | 0 critique, 0 élevée, 1 moyenne (P1), 3 basses (P2 à P4), 6 infos (I1 à I6) |
| dev-symfony | sonnet | correctifs P1, P3, P4, I1, I2 avec tests ; section « Révision après audit » dans l'ADR |
| devops | sonnet | correctif P2 : jeton masqué dans les journaux nginx (dev, prod) et Caddy, validé (`nginx -t`, `caddy validate`, journaux réels) |
| redacteur-docs | haiku | schéma BDD, vue d'ensemble, docker-setup, README |
| verificateur | haiku | OK : 929 tests, 7049 assertions (10 min 36 s), lints, traductions, schéma, migrations, PHPStan, CS-Fixer, `composer audit` |

**Échecs et reprises** :
- **PHPUnit bloqué plus d'une heure** (suite lancée à 13:11 par `dev-symfony`) : ce n'était pas un verrou MariaDB (aucune transaction en attente). Le processus enchaînait les remises à zéro de `app_test` (migrations rejouées par Foundry avant chaque test). L'agent avait lancé une seconde suite complète en parallèle sur la même base `app_test` (interdit par le projet) ; elle s'est terminée à 14:10 avec 3 défauts. L'option `--no-progress` masquait tout avancement. Les `kill` de l'agent avaient échoué (PID de l'hôte au lieu du PID du conteneur). La session principale a arrêté uniquement ce processus (PID 840 du conteneur php), sans perte de fichiers. Les 3 défauts ont une cause connue : 2 erreurs dues à la table manquante (migration pas encore faite) et 1 test de routes publiques à compléter. Aucun test ne bloque quand on le lance seul. Ensuite, les agents ont lancé leurs tests fichier par fichier, sous `timeout 300`, en vérifiant d'abord `docker compose top php`, puis une seule suite complète avec `--log-events-text` (929 tests commencés, 929 terminés).
- Le test laissé rouge volontairement par `testeur` (mot de passe vide → 500, défaut qui existait déjà sur l'inscription) a été corrigé par `dev-symfony` (P3).

## Fichier(s) modifié(s)

- `composer.json` — modifié
- `composer.lock` — modifié
- `symfony.lock` — modifié
- `config/bundles.php` — modifié
- `config/reference.php` — modifié
- `config/packages/reset_password.yaml` — créé
- `config/packages/rate_limiter.yaml` — modifié
- `config/packages/messenger.yaml` — modifié
- `migrations/Version20261213131917.php` — créé
- `src/Entity/ResetPasswordRequest.php` — créé
- `src/Repository/ResetPasswordRequestRepository.php` — créé
- `src/Controller/ResetPasswordController.php` — créé
- `src/Controller/Admin/UserCrudController.php` — modifié
- `src/Dto/ForgotPasswordData.php` — créé
- `src/Dto/ResetPasswordData.php` — créé
- `src/Dto/RegistrationData.php` — modifié
- `src/Form/ForgotPasswordFormType.php` — créé
- `src/Form/ResetPasswordFormType.php` — créé
- `src/Message/PasswordResetRequested.php` — créé
- `src/MessageHandler/PasswordResetRequestedHandler.php` — créé
- `src/Routing/PublicUrlGenerator.php` — créé
- `src/Service/Security/PasswordResetRequester.php` — créé
- `src/Service/Security/PasswordResetter.php` — créé
- `src/Service/Security/PasswordResetMailer.php` — créé
- `src/Service/Security/PasswordChangedMailer.php` — créé
- `src/Service/Security/InvalidPasswordResetLinkException.php` — créé
- `src/Service/Security/PasswordResetThrottledException.php` — créé
- `src/Service/UserRegistration.php` — modifié
- `src/EventListener/PasswordResetRateLimitListener.php` — créé
- `src/Validator/StrongPassword.php` — créé
- `src/Command/UserPasswordCommand.php` — modifié
- `templates/security/forgot_password_request.html.twig` — créé
- `templates/security/forgot_password_check_email.html.twig` — créé
- `templates/security/reset_password.html.twig` — créé
- `templates/security/login.html.twig` — modifié
- `templates/email/reset_password.html.twig` — créé
- `templates/email/password_changed.html.twig` — créé
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `docker/nginx/default.conf` — modifié
- `docker/nginx/prod.conf` — modifié
- `docker/caddy/Caddyfile` — modifié
- `tests/Controller/ResetPasswordTest.php` — créé
- `tests/Controller/ResetPasswordLimitesTest.php` — créé
- `tests/Service/Security/PasswordResetRequestedHandlerTest.php` — créé
- `tests/Service/Security/PasswordMailersTest.php` — créé
- `tests/Service/Security/PasswordResetterTest.php` — créé
- `tests/Routing/PublicUrlGeneratorTest.php` — créé
- `tests/Validator/StrongPasswordTest.php` — créé
- `tests/Entity/ResetPasswordRequestTest.php` — créé
- `tests/Command/UserCommandsTest.php` — modifié
- `tests/Controller/SecuriteI18nTest.php` — modifié
- `tests/Controller/SecurityTest.php` — modifié
- `tests/Admin/UserCrudTest.php` — modifié
- `docs/architecture/decisions/0008-reinitialisation-du-mot-de-passe.md` — créé
- `docs/architecture/database-schema.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `README.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-13_14-52_Mot-de-passe-oublie.md` — créé

## Résumé des changements

- **Bundle** `symfonycasts/reset-password-bundle` v1.26.1, classes écrites à la main. Entité `ResetPasswordRequest` en UUIDv7, FK `ON DELETE CASCADE`, migration.
- **Routes localisées** : `app_forgot_password_request`, `app_forgot_password_check_email` et `app_reset_password`, chacune en fr, en, es et nl.
- **Demande traitée par le worker** (`PasswordResetRequested`, `sync` en test) ; réponse toujours identique, que le compte existe ou non (anti-énumération).
- **Lien** : valable 1 h, 15 min minimum entre deux demandes. Le jeton est mis en session, puis l'URL est rechargée sans jeton. Message unique « lien invalide ou expiré » ; `Cache-Control: no-store`.
- **Après la réinitialisation** :
  - redirection vers la connexion, sans connexion automatique ;
  - toutes les demandes du compte supprimées ;
  - session migrée, autres sessions déconnectées ;
  - email « mot de passe modifié ».
- **Limiteurs** :
  - `password_reset_ip` : 5 par 15 min ;
  - `password_reset_email` : 3 par heure, clé HMAC ;
  - `password_reset_submit` : 10 par 15 min ;
  - `password_reset_link` : 30 par 15 min, sur le GET.
- **Contrainte commune** `StrongPassword` pour l'inscription et la réinitialisation (messages inchangés).
- **Révocation des demandes en cours** :
  - par `app:user:password` ;
  - quand l'administrateur change l'email dans le back-office (P1, aucun texte ajouté, le back-office reste en français).
- **Correctifs d'audit** :
  - P3 : mot de passe vide → 422 au lieu de 500 (inscription comprise) ;
  - P4 : en cas d'échec d'envoi, seule la demande créée est supprimée ;
  - P2 : jeton masqué dans les journaux nginx et Caddy.
- **Traductions** fr, en, es et nl des pages et des deux emails.

## Raison

Point 3 de la feuille de route (mot de passe oublié). Choix validés par l'utilisateur le 2026-12-13 (les 8 recommandations du plan).

## Vérification

`verificateur` : **OK**
- PHPUnit : 929 tests, 7049 assertions, code 0, 10 min 36 s ; journal d'événements avec 929 tests commencés et 929 terminés.
- Lints conteneur, Twig (35 fichiers) et YAML (45 fichiers) : OK.
- `lint:translations` et `check-translations.sh` : OK.
- `doctrine:schema:validate` en dev et en test : OK ; aucune migration en attente.
- PHPStan : 0 erreur ; CS-Fixer : 0 fichier sur 234 ; `composer audit` : aucune vulnérabilité.
- Routes : 12.
- Worker : sans erreur, avec un avertissement de dépréciation Doctrine `orderBy()` déjà listé dans « À faire ».

## Mémoire

`.claude/MEMORY.md` :
- « Décisions » : entrée ADR 0008, ajoutée par `architecte` ;
- « Point de reprise » : nouvelle entrée ;
- « À faire » : réinitialisation cochée, suites de l'audit (I4, I6, profil).

## Message de commit proposé

```
feat: mot de passe oublié (ADR 0008) — reset-password-bundle, demande traitée par le worker, emails traduits fr/en/es/nl, limiteurs, StrongPassword commune, correctifs d'audit (révocation au changement d'email, mot de passe vide en 422, jeton masqué dans les journaux)
```
