# Mot de passe oublié : correctifs de revue (Referer, jeton hors file, file unique, consommation atomique)

- **Date** : 2026-12-13 18:24
- **Branche** : feature_18_mot_de_passe_oublie

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | session de correction indépendante : lecture du diff, correctifs des 4 résultats de revue, tests, linters, ADR et docs, fiche |

**Échecs et reprises** : premier passage de `PasswordResetRequestedHandlerTest::testLeJetonNEstJamaisSerialiseDansLaFileMessenger` en échec (le bus tracé enregistre deux fois le même envoi en test) : comparaison faite sur les classes distinctes. Contre-épreuves : avec l'ancien `MailerInterface`, le test du jeton échoue ; sans le claim, les deux tests de concurrence échouent.

## Fichier(s) modifié(s)

- `src/Controller/ResetPasswordController.php` — modifié
- `src/Service/Security/PasswordResetMailer.php` — modifié
- `src/MessageHandler/PasswordResetRequestedHandler.php` — modifié (commentaire)
- `src/Service/Security/PasswordResetter.php` — modifié
- `src/Repository/ResetPasswordRequestRepository.php` — modifié
- `config/packages/messenger.yaml` — modifié (commentaire)
- `docker/nginx/default.conf` — modifié
- `docker/nginx/prod.conf` — modifié
- `tests/Controller/ResetPasswordTest.php` — modifié
- `tests/Service/Security/PasswordResetRequestedHandlerTest.php` — modifié
- `tests/Service/Security/PasswordResetterTest.php` — modifié
- `docs/architecture/decisions/0008-reinitialisation-du-mot-de-passe.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `documentation-dev/2026-12-13_18-24_Mot-de-passe-oublie-correctifs-revue.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- **Referer** : la redirection qui retire le jeton de l'URL porte `Referrer-Policy: no-referrer`. nginx (dev et prod) n'ajoute plus sa politique globale que si Symfony n'en pose pas (`map $upstream_http_referrer_policy`), sinon le second en-tête (celui de nginx) l'emportait. Vérifié par `curl` à travers nginx : un seul en-tête `no-referrer` sur la redirection, `strict-origin-when-cross-origin` ailleurs.
- **Jeton hors de `messenger_messages`** : `PasswordResetMailer` envoie par `TransportInterface` (`mailer.transports`) au lieu de `MailerInterface` : plus de `SendEmailMessage`, envoi synchrone depuis le handler asynchrone ; les échecs sont relancés et réessayés par le message `PasswordResetRequested` (nouveau jeton à chaque tentative).
- **File unique** : conséquence du point précédent, plus de second message susceptible de partir tardivement avec un lien expiré.
- **Consommation atomique** : `ResetPasswordRequestRepository::claim()` (`DELETE` conditionnel : sélecteur, compte, `expiresAt > now`) dans la transaction de `PasswordResetter::reset()`, avant le changement de hash ; horloge PSR injectée ; booléen renvoyé par la transaction (pas d'exception, l'EntityManager reste ouvert).
- Tests ajoutés : `ResetPasswordTest::testLaRedirectionQuiRetireLeJetonEstEnNoReferrer` (4 langues), `PasswordResetRequestedHandlerTest::testLeJetonNEstJamaisSerialiseDansLaFileMessenger`, `PasswordResetterTest::testDeuxSoumissionsSimultaneesDuMemeJetonUneSeuleAboutit`, `PasswordResetterTest::testUneDemandeExpireeAuMomentDeLaConsommationNEstPasConsommee` ; bouchons du handler passés de `MailerInterface` à `TransportInterface`.
- ADR 0008 : section « Révision 2 après revue » et mentions de la décision initiale remplacée (§2, §3, §4, §5, Conséquences).

## Raison

Quatre résultats de revue : fuite possible du jeton par le Referer, jeton en clair sérialisé dans `messenger_messages` / `failed`, double file (envoi tardif d'un lien expiré), deux soumissions simultanées du même jeton pouvant toutes deux changer le mot de passe.

## Vérification

`verificateur` non lancé (pas de suite complète : une autre revue concurrente utilise la base `app_test`). Tests ciblés lancés un à un, au premier plan :
- `tests/Service/Security` : OK (20 tests, 100 assertions) ;
- `tests/Controller/ResetPasswordTest.php`, `ResetPasswordLimitesTest.php`, `tests/Entity/ResetPasswordRequestTest.php`, `tests/Command/UserCommandsTest.php`, `tests/Admin/UserCrudTest.php` : OK (95 tests, 751 assertions) ;
- `lint:container`, `lint:twig`, `lint:yaml` : OK ; PHPStan : 0 erreur ; PHP-CS-Fixer `--dry-run` : 0 fichier ; `nginx -t` dev et prod : OK.
Suite complète à relancer seule avant le commit.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » mis à jour.

## Message de commit proposé

```
fix: mot de passe oublié, correctifs de revue (no-referrer, jeton hors file Messenger, consommation atomique du jeton)
```
