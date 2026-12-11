# Annulation automatique des commandes expirées (ADR 0007)

- **Date** : 2026-12-11 12:05
- **Branche** : feature_17_annulations_commandes

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | démarrage de Docker Desktop et de la stack, deux questionnaires (4 + 4 choix de l'utilisateur), orchestration, démarrage du worker, rédaction de la fiche, mise à jour de la mémoire |
| architecte | opus | ADR 0007 rédigée (plan en 6 lots), puis passée en « acceptée » avec les réponses de l'utilisateur ; renvoi ajouté dans l'ADR 0005 |
| dev-symfony | sonnet | lot 1 : scheduler + clock, `OrderPaymentDeadline`, `ExpiredOrderCanceller`, commande `app:orders:cancel-expired`, `MainSchedule`, email d'annulation traduit, garde `pay`, voter, `PaymentProcessor`, page de commande (échéance), `ORDER_PAYMENT_TTL`, commande de démo expirée ; migration de traduction manquante appliquée en dev |
| devops | sonnet | lot 2 : service `worker` en dev, worker de préprod sur `async scheduler_default` (un seul réplica), `ORDER_PAYMENT_TTL` transmise en préprod |
| testeur | sonnet | lot 3 : 10 fichiers de tests ; suite complète OK (807 tests) ; aucun bug trouvé |
| auditeur-securite | opus | 0 critique, 0 élevée, 0 moyenne, 4 basses (B1 à B4), 7 infos ; `composer audit` propre |
| redacteur-docs | haiku | lot 5 : docker-setup, vps-preprod, overview, database-schema, README |
| devops | sonnet | correctif B4 : worker de préprod en lecture seule, `cap_drop`, `no-new-privileges`, sans volumes `uploads` / `media` |
| dev-symfony | sonnet | correctifs B1, B2, B3, I1 : TTL borné (PT5M à P7D, minutes entières, ni mois ni années, secondes fixes), durée exacte dans l'email (heures ou minutes), `DEFAULT_URI` de dev avec le port 8000 ; tests mis à jour |
| verificateur | haiku | OK : 833 tests, 6241 assertions, lints, traductions, PHPStan 0, CS-Fixer 0, composer validate / audit, schéma, compose dev et prod, scheduler, worker sans erreur |

**Échecs et reprises** : aucun renvoi d'agent. Au lot 1, le chargement des fixtures échouait parce que la migration `Version20261210115610` (traduction) n'était pas appliquée sur la base de dev de ce poste : appliquée, sans nouvelle migration.

## Fichier(s) modifié(s)

- `.claude/MEMORY.md` — modifié
- `.env` — modifié
- `.env.prod.example` — modifié
- `README.md` — modifié
- `compose.yaml` — modifié
- `compose.prod.yaml` — modifié
- `composer.json` — modifié
- `composer.lock` — modifié
- `symfony.lock` — modifié
- `config/packages/messenger.yaml` — modifié
- `config/reference.php` — modifié (régénéré par Symfony)
- `config/services.yaml` — modifié
- `docs/architecture/database-schema.md` — modifié
- `docs/architecture/decisions/0005-workflow-order-process-et-passage-en-caisse.md` — modifié
- `docs/architecture/decisions/0007-annulation-automatique-des-commandes-expirees.md` — créé
- `docs/architecture/overview.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `src/Command/CancelExpiredOrdersCommand.php` — créé
- `src/Scheduler/MainSchedule.php` — créé
- `src/Service/Order/ExpiredOrderCanceller.php` — créé
- `src/Service/Order/ExpiredOrdersReport.php` — créé
- `src/Service/Order/OrderCancellationMailer.php` — créé
- `src/Service/Order/OrderEmailContextFactory.php` — créé
- `src/Service/Order/OrderPaymentDeadline.php` — créé
- `src/Controller/CheckoutController.php` — modifié
- `src/Controller/FakePaymentController.php` — modifié
- `src/Factory/OrderFactory.php` — modifié
- `src/Repository/OrderRepository.php` — modifié
- `src/Security/Voter/OrderVoter.php` — modifié
- `src/Service/Payment/OrderConfirmationMailer.php` — modifié
- `src/Service/Payment/PaymentProcessingResult.php` — modifié
- `src/Service/Payment/PaymentProcessor.php` — modifié
- `src/Story/AppStory.php` — modifié
- `src/Workflow/OrderGuardSubscriber.php` — modifié
- `templates/email/order_cancelled_expired.html.twig` — créé
- `templates/order/show.html.twig` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `tests/Command/CancelExpiredOrdersCommandTest.php` — créé
- `tests/Controller/PaiementCommandeExpireeTest.php` — créé
- `tests/Payment/PaymentProcessorExpirationTest.php` — créé
- `tests/Repository/OrderRepositoryExpiredTest.php` — créé
- `tests/Scheduler/MainScheduleTest.php` — créé
- `tests/Security/OrderVoterExpirationTest.php` — créé
- `tests/Service/Order/AnnulationSansEmailTest.php` — créé
- `tests/Service/Order/ExpiredOrderCancellerTest.php` — créé
- `tests/Service/Order/OrderPaymentDeadlineTest.php` — créé
- `tests/Workflow/OrderGuardPaiementExpireTest.php` — créé
- `tests/Security/OrderVoterTest.php` — modifié
- `tests/Service/OrderConfirmationMailerTest.php` — modifié
- `tests/Story/DonneesDeDemoTest.php` — modifié
- `tests/Workflow/OrderGuardSubscriberTest.php` — modifié
- `documentation-dev/2026-12-11_12-05_Annulation-automatique-commandes-expirees.md` — créé

## Résumé des changements

- **Échéance** : `createdAt` + `ORDER_PAYMENT_TTL` (défaut `PT24H`), calculée par `OrderPaymentDeadline` (horloge injectée, borne incluse, secondes fixes ; TTL de PT5M à P7D, minutes entières, ni mois ni années).
- **Annulation** : `app:orders:cancel-expired` (`--dry-run`, `--limit=200`), lancée par Symfony Scheduler toutes les 15 min ; une transaction et un verrou pessimiste par commande, revérification sous verrou, transition `cancel` du workflow, idempotente.
- **Email** : traduit dans la langue de la commande, envoyé après commit, durée exacte (heures ou minutes) ; annulation admin et « Abandon » inchangées, sans email.
- **Paiement refusé après l'échéance** : garde `pay` (évaluée sous verrou), voter `ORDER_PAY`, flash traduit dans `FakePaymentController`.
- **Page de commande** : « à payer avant le … » et mention « délai dépassé » (format `d/m/Y H:i`, en attendant R6).
- **Docker** : service `worker` en dev (emails asynchrones + Scheduler) ; worker de préprod sur `async scheduler_default`, un seul réplica, durci (B4).
- **Démo** : 7e commande, `pending_payment`, créée il y a 2 jours (annulée au premier passage du Scheduler).
- Aucune migration.

## Raison

Point 2 de la feuille de route après la traduction : les commandes `pending_payment` ne doivent pas rester ouvertes indéfiniment (`app.order_payment_ttl` existait depuis l'étape 9 sans être utilisé).

## Vérification

`verificateur` : **OK** — PHPUnit 833 tests / 6241 assertions, `lint:container`, `lint:twig`, `lint:yaml`, `lint:translations`, `check-translations.sh` (bit exécutable 100755), PHPStan 0, CS-Fixer 0, `composer validate --strict`, `composer audit` sans vulnérabilité, `doctrine:schema:validate`, `docker compose config` (dev et prod), `debug:scheduler`. Le worker a réellement annulé la commande de démo expirée et envoyé l'email (11:34), sans erreur.

Non bloquant : dépréciation Doctrine `orderBy()` avec une direction en chaîne (`OrderRepository`, `ProductRepository`, `CategoryRepository`) — ajoutée à « À faire ».

Infos d'audit gardées pour plus tard : I2 (premier passage 15 min après le démarrage du worker), I3 (Stripe : `confirm()` avant la garde, session à faire expirer avant l'échéance), I4 (emails sérialisés dans `messenger_messages`, purger `failed` en préprod), I5 (email perdu si le processus s'arrête juste après le commit), I6 (destinataire non figé), I7 (redémarrer le worker après une modification).

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée), « À faire » (annulation cochée, dépréciation `orderBy`, durcissement du service `php` de préprod, purge de `failed`), « Décisions » (ligne ADR 0007 complétée par les bornes du TTL).

## Message de commit proposé

```
feat: annulation automatique des commandes expirées (ADR 0007)

Scheduler toutes les 15 min (app:orders:cancel-expired), paiement refusé
après l'échéance (garde pay, voter), email d'annulation traduit, échéance
affichée sur la page de commande, ORDER_PAYMENT_TTL borné (PT5M à P7D),
service worker en dev et worker de préprod durci, tests et documentation.
```
