# Modification du profil client (ADR 0009)

- **Date** : 2026-12-13 20:03
- **Branche** : feature_19_modification_profil (empilée sur `feature_18_mot_de_passe_oublie`, commit `f7d446c`)

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | Inspection en lecture seule et plan (décisions D1 à D12 acceptées et précisées par l'utilisateur). Préparation du worktree : montage Docker vérifié (`.git` du conteneur = worktree feature19), `.env.local` propre au worktree avec un nouvel `APP_SECRET`, `composer install`, worker redémarré. Spécification commune, orchestration, relecture du code, rédaction de la fiche et du point de reprise |
| architecte | opus | Rédaction de l'ADR 0009 (statut acceptée) et de sa ligne dans « Décisions ». A signalé 7 points, dont la restauration du hash en cas d'échec d'écriture, transmise à dev-symfony |
| dev-symfony | sonnet | Implémentation : deux pages, DTO, formulaires, contraintes `EmailAvailable` et `NotCurrentPassword`, services `ProfileUpdater`, `PasswordChanger`, `EmailChangedMailer`, limiteur `account_update`, gabarits, traductions fr/en/es/nl. Tests ciblés, lints, PHPStan et CS-Fixer OK |
| testeur | sonnet | 98 tests (accès, profil, mot de passe, sessions à deux clients, CSRF, champs injectés, limiteur, course à l'écriture, journaux, accessibilité). A trouvé un bug : champ vide → 500 |
| auditeur-securite | opus | Audit en parallèle de testeur : 0 critique, 0 élevée, 1 moyenne (M1), 3 basses (B1 à B3), 5 informations (I1 à I5) |
| dev-symfony | sonnet | Correctifs : bug du champ vide, clé de message distincte, M1, B1, B2, B3, I1, I4. Tests ciblés OK (257 tests) |
| testeur | sonnet | Tests des correctifs. Tests ciblés OK (321 tests, 2663 assertions), aucun bug trouvé |
| architecte | opus | ADR 0009 : corps corrigé, section « Révision 1 (audit) » ajoutée, ligne de MEMORY mise à jour |
| redacteur-docs | haiku | overview.md (§5.2), database-schema.md, vps-preprod.md (limiteurs), README.md |
| verificateur | haiku | Verdict OK : suite complète initiale, 1116 tests, 8207 assertions ; après le correctif indépendant du back-office, suite complète finale : 1118 tests, 8210 assertions |

**Échecs et reprises** :
- Bug trouvé par testeur : un prénom, un nom ou un email vide sur `/compte/profil` provoquait une erreur 500 (`InvalidTypeException`, `null` dans une propriété `string`). Renvoyé à dev-symfony et corrigé avec `empty_data` ; les deux tests concernés sont passés au vert.
- Constats de l'audit renvoyés à dev-symfony puis couverts par testeur.

## Fichier(s) modifié(s)

- `src/Controller/AccountController.php` — modifié
- `src/Controller/Admin/UserCrudController.php` — modifié
- `src/Entity/User.php` — modifié
- `src/Service/UserRegistration.php` — modifié
- `src/Service/Security/PasswordResetRequester.php` — modifié
- `src/Dto/Account/ProfileData.php` — créé
- `src/Dto/Account/PasswordChangeData.php` — créé
- `src/Form/ProfileFormType.php` — créé
- `src/Form/PasswordChangeFormType.php` — créé
- `src/Security/EmailNormalizer.php` — créé
- `src/Service/Account/ProfileUpdater.php` — créé
- `src/Service/Account/ProfileChange.php` — créé
- `src/Service/Account/PasswordChanger.php` — créé
- `src/Service/Account/EmailChangedMailer.php` — créé
- `src/Service/Account/PasswordAttemptGuard.php` — créé
- `src/Validator/EmailAvailable.php` — créé
- `src/Validator/EmailAvailableValidator.php` — créé
- `src/Validator/CurrentPassword.php` — créé
- `src/Validator/CurrentPasswordValidator.php` — créé
- `src/Validator/NotCurrentPassword.php` — créé
- `src/Validator/NotCurrentPasswordValidator.php` — créé
- `src/EventListener/AccountRateLimitListener.php` — créé
- `config/packages/rate_limiter.yaml` — modifié
- `config/services.yaml` — modifié
- `templates/account/index.html.twig` — modifié
- `templates/account/profile.html.twig` — créé
- `templates/account/password.html.twig` — créé
- `templates/email/email_changed.html.twig` — créé
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `translations/validators+intl-icu.fr.yaml` — modifié
- `translations/validators+intl-icu.en.yaml` — modifié
- `translations/validators+intl-icu.es.yaml` — modifié
- `translations/validators+intl-icu.nl.yaml` — modifié
- `tests/Controller/CompteTestTrait.php` — créé
- `tests/Controller/AccountProfileTest.php` — créé
- `tests/Controller/AccountPasswordTest.php` — créé
- `tests/Controller/AccountSessionsTest.php` — créé
- `tests/Controller/AccountLimitesTest.php` — créé
- `tests/Controller/AccountEchecsMotDePasseTest.php` — créé
- `tests/Controller/AccountAvisAdresseTest.php` — créé
- `tests/Controller/AccountEmailNonNormaliseTest.php` — créé
- `tests/Service/Account/ProfileUpdaterTest.php` — créé
- `tests/Service/Account/PasswordChangerTest.php` — créé
- `tests/Service/Account/PasswordAttemptGuardTest.php` — créé
- `tests/Service/NormalisationEmailTest.php` — créé
- `tests/Validator/EmailAvailableValidatorTest.php` — créé
- `tests/Validator/NotCurrentPasswordValidatorTest.php` — créé
- `tests/Validator/CurrentPasswordValidatorTest.php` — créé
- `tests/Security/EmailNormalizerTest.php` — créé
- `tests/Entity/UserSerialisationTest.php` — créé
- `tests/Admin/UserCrudTest.php` — modifié
- `docs/architecture/decisions/0009-modification-du-profil.md` — créé
- `docs/architecture/overview.md` — modifié
- `docs/architecture/database-schema.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `README.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-13_20-03_Modification-du-profil-client.md` — créé

Hors Git : `.env.local` (créé, propre au worktree, nouvel `APP_SECRET`) et `vendor/` (installé).

## Résumé des changements

- **Deux pages**, avec des liens depuis `/compte` :
  - `app_account_profile` (`/fr/compte/profil`, `/en/account/profile`, `/es/cuenta/perfil`, `/nl/account/profiel`) : prénom, nom, email ;
  - `app_account_password` (`/fr/compte/mot-de-passe`, `/en/account/password`, `/es/cuenta/contrasena`, `/nl/account/wachtwoord`).
- **Formulaires** :
  - les DTO ne sont jamais liés à l'entité `User` du jeton, et la page agit toujours sur `#[CurrentUser]` ;
  - en cas d'erreur, réponse 422 ; en cas de succès, redirection vers `/compte` avec un message flash.
- **Mot de passe actuel** :
  - exigé pour changer l'email (groupe de validation conditionnel) et pour changer le mot de passe ; il n'est pas demandé pour le prénom et le nom ;
  - contrôlé par la contrainte `CurrentPassword`, qui compte aussi les échecs.
- **Nouveau mot de passe** :
  - règles de robustesse de `StrongPassword` ;
  - doit être différent de l'actuel, mais ce contrôle n'est évalué qu'une fois le mot de passe actuel prouvé (`GroupSequence`).
- **Email** :
  - normalisé partout par `EmailNormalizer`, aussi à l'inscription, au mot de passe oublié et dans le back-office ;
  - unicité vérifiée par `EmailAvailable`, sans compter l'utilisateur lui-même ;
  - si deux comptes prennent la même adresse en même temps, l'erreur d'écriture est rattrapée, les valeurs de l'entité sont restaurées et l'EntityManager réinitialisé.
- **Changement d'email** :
  - les demandes de réinitialisation sont supprimées dans la même transaction ;
  - un avis part à l'ANCIENNE adresse, sans lien ni nouvelle adresse, avec une adresse de support (`app.support_email`) et un `replyTo` vers elle.
- **Changement de mot de passe** :
  - les demandes de réinitialisation sont supprimées ;
  - l'email « mot de passe modifié » (ADR 0008) est envoyé.
- **Sessions** :
  - après un changement d'email ou de mot de passe, la session courante reste connectée et reçoit un nouvel identifiant (`migrate(true)`) ; les autres sessions sont déconnectées ;
  - `User::__serialize()` ne met plus le hash en session, seulement son crc32c.
- **Limiteurs** :
  - `account_update` : 5 POST par 15 min, par page et par utilisateur ;
  - `account_password_failures` : 20 échecs du mot de passe actuel par 24 h et par utilisateur, partagé par les deux pages ; une fois épuisé, réponse 429 sans évaluer le mot de passe.
- **Journaux** : UUID de l'utilisateur seulement ; en cas d'échec d'envoi d'email, seulement la classe et le code de l'exception.
- **Accessibilité** : `autocomplete`, aide reliée au champ, `aria-invalid` sur les champs en erreur, `<h1>`, aucun JavaScript inline.
- **Traductions** : fr, en, es et nl. Le back-office reste en français.
- Aucune migration.

## Raison

Point 4 de la feuille de route (« modification du profil client »), selon les décisions de l'utilisateur du 2026-12-13. La branche est empilée sur la 18 pour réutiliser `StrongPassword`, `PasswordChangedMailer` et la révocation des demandes de réinitialisation.

## Vérification

`verificateur` rend **OK** :
- lint:container, lint:twig (38 fichiers), lint:yaml (45 fichiers), lint:translations et `check-translations.sh` (dans le conteneur) : OK ;
- PHPStan : 0 erreur ; php-cs-fixer : 0 fichier à corriger sur 272 ;
- `composer validate --strict` : valide ; `composer audit` : aucune vulnérabilité ;
- `doctrine:schema:validate --env=test` : en phase ;
- **PHPUnit complet final : OK (1118 tests, 8210 assertions), 14 min 15 s**, aucune dépréciation, une seule suite lancée.

## Mémoire

`.claude/MEMORY.md` mis à jour :
- « Point de reprise » : nouvelle entrée ;
- « Décisions » : ligne ADR 0009 (architecte) ;
- « À faire » : avis et sessions quand l'admin change l'email ; adresse de support à définir pour la préproduction ; thème de formulaire accessible global.

## Message de commit proposé

```
feat: modification du profil client (prénom, nom, email, mot de passe) avec ré-authentification, avis à l'ancienne adresse et correctifs d'audit (ADR 0009)
```
