# Paiement Stripe en mode test (ADR 0010)

- **Date** : 2026-12-14 02:10
- **Branche** : feature_20_stripe_test (empilée sur feature_19, `e34e85d`)

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | orchestration, `composer install` du worktree, recréation du worker, ajout de `APP_STRIPE_INSTANCE` en préprod, fiche et mémoire |
| architecte | opus | ADR 0010 (D1 à D15 de l'utilisateur + choix détaillés, 10 lots), ligne « Décisions » |
| dev-symfony | sonnet | lot 1 : socle multi-passerelles (registre, interface `provider/initiate/refund/abandon`, `PaymentFailureReason` B2, `PaymentApplier`), dépendances stripe-php 23.1, symfony/webhook, symfony/remote-event ; 424 tests ciblés OK |
| devops | sonnet | lot 7 (en parallèle) : service `stripe-cli` (profil `stripe`), CSP `form-action` + `https://checkout.stripe.com`, Caddy, variables de préprod |
| migrations | sonnet | lot 2 : colonnes `orders`, entité `StripeProcessedEvent`, migration `Version20261213231559` (dev + test), `recordPayment()` ; 298 tests ciblés OK |
| dev-symfony | sonnet | lots 3-4 : `app_order_pay` (POST, CSRF, limiteur), `StripeApi` / `StripePhpApi` / `InMemoryStripeApi`, session Checkout (D9, D12, D13), remboursement back-office (A10), traductions |
| dev-symfony | sonnet | lots 5-6 : webhook signé (parser, consumer, handler, remboursement automatique, email), pare-feu `webhook`, routage Messenger, traductions fr/en/es/nl |
| testeur | sonnet | lot 8 : ~165 tests (webhook, démarrage, retour, back-office, concurrence, journaux) ; suite complète OK (1318 tests, 1 sauté = bug signalé) |
| auditeur-securite | opus | lot 9 (en parallèle du testeur) : 0 critique, 1 élevée (P1), 2 moyennes (P2, P3), 6 basses (P4 à P9), 4 infos |
| dev-symfony | sonnet | correctifs P1, P2, P5, P6, P8, P9, I1 et bug du testeur, avec tests |
| devops | sonnet | correctifs P4, P7, I4 ; worker sur `async stripe_webhooks scheduler_default` |
| architecte | opus | ADR 0010 « Révision 1 » (écarts après audit) |
| redacteur-docs | haiku | lot 10 : overview, schéma, docker-setup, vps-preprod, README |
| verificateur | haiku | **OK** |

**Échecs et reprises** : aucun échec d'agent. Le testeur a trouvé un bug (`verifyWebhookEvent` : 500 au lieu de 406 sur un événement signé sans `data.object`), corrigé au passage des correctifs d'audit. `redacteur-docs` a signalé l'absence de `APP_STRIPE_INSTANCE` dans `compose.prod.yaml` : ajoutée par la session principale.

## Fichier(s) modifié(s)

- `.claude/MEMORY.md` — modifié
- `.env` — modifié
- `.env.prod.example` — modifié
- `.env.test` — modifié
- `.gitignore` — modifié
- `README.md` — modifié
- `compose.prod.yaml` — modifié
- `compose.yaml` — modifié
- `composer.json` — modifié
- `composer.lock` — modifié
- `config/packages/messenger.yaml` — modifié
- `config/packages/rate_limiter.yaml` — modifié
- `config/packages/security.yaml` — modifié
- `config/packages/twig.yaml` — modifié
- `config/reference.php` — modifié
- `config/services.yaml` — modifié
- `docker/caddy/Caddyfile` — modifié
- `docker/nginx/default.conf` — modifié
- `docker/nginx/prod.conf` — modifié
- `docker/php/dev.ini` — modifié
- `docker/php/prod.ini` — modifié
- `docs/architecture/database-schema.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `src/Controller/Admin/OrderCrudController.php` — modifié
- `src/Controller/CheckoutController.php` — modifié
- `src/Controller/FakePaymentController.php` — modifié
- `src/Entity/Order.php` — modifié
- `src/EventListener/FakePaymentSwitchListener.php` — modifié
- `src/EventListener/PaymentRateLimitListener.php` — modifié
- `src/Factory/OrderFactory.php` — modifié
- `src/Payment/FakePaymentGateway.php` — modifié
- `src/Payment/PaymentGatewayInterface.php` — modifié
- `src/Payment/PaymentResult.php` — modifié
- `src/Scheduler/MainSchedule.php` — modifié
- `src/Service/Admin/OrderTransitionHandler.php` — modifié
- `src/Service/Order/ExpiredOrderCanceller.php` — modifié
- `src/Service/Order/OrderPaymentDeadline.php` — modifié
- `src/Service/Payment/PaymentProcessingResult.php` — modifié
- `src/Service/Payment/PaymentProcessor.php` — modifié
- `symfony.lock` — modifié
- `templates/order/show.html.twig` — modifié
- `tests/Admin/OrderCrudTest.php` — modifié
- `tests/Controller/FakePaymentTest.php` — modifié
- `tests/Controller/LimitesPaiementTest.php` — modifié
- `tests/Controller/PaiementCommandeExpireeTest.php` — modifié
- `tests/I18n/LocalesTest.php` — modifié
- `tests/Payment/FakePaymentGatewayTest.php` — modifié
- `tests/Payment/PaymentProcessorTest.php` — modifié
- `tests/Scheduler/MainScheduleTest.php` — modifié
- `tests/Service/Order/ExpiredOrderCancellerTest.php` — modifié
- `tests/Workflow/OrderStatusMarkingStoreTest.php` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.es.yaml` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.nl.yaml` — modifié
- `config/packages/webhook.yaml` — créé
- `config/routes/webhook.yaml` — créé
- `docs/architecture/decisions/0010-paiement-stripe-mode-test.md` — créé
- `migrations/Version20261213231559.php` — créé
- `src/Command/RetryPendingStripeRefundsCommand.php` — créé
- `src/Controller/OrderPaymentController.php` — créé
- `src/Entity/StripeProcessedEvent.php` — créé
- `src/Enum/AutoRefundReason.php` — créé
- `src/Enum/StripeEventOutcome.php` — créé
- `src/Payment/PaymentFailureReason.php` — créé
- `src/Payment/PaymentGatewayRegistry.php` — créé
- `src/Payment/PaymentOrderNotPendingException.php` — créé
- `src/Payment/PaymentProvider.php` — créé
- `src/Payment/PaymentRefundException.php` — créé
- `src/Payment/PaymentUnavailableException.php` — créé
- `src/Payment/Stripe/CheckoutLineItem.php` — créé
- `src/Payment/Stripe/CheckoutSessionRequest.php` — créé
- `src/Payment/Stripe/CreatedCheckoutSession.php` — créé
- `src/Payment/Stripe/InvalidStripeSignatureException.php` — créé
- `src/Payment/Stripe/StripeApi.php` — créé
- `src/Payment/Stripe/StripeApiException.php` — créé
- `src/Payment/Stripe/StripeCheckoutSessionFactory.php` — créé
- `src/Payment/Stripe/StripeConfigurationException.php` — créé
- `src/Payment/Stripe/StripeInstance.php` — créé
- `src/Payment/Stripe/StripePaymentGateway.php` — créé
- `src/Payment/Stripe/StripePhpApi.php` — créé
- `src/Payment/Stripe/VerifiedStripeEvent.php` — créé
- `src/RemoteEvent/StripeWebhookConsumer.php` — créé
- `src/Repository/StripeProcessedEventRepository.php` — créé
- `src/Service/Payment/NotPayableNotifier.php` — créé
- `src/Service/Payment/OrderPaymentRefundedMailer.php` — créé
- `src/Service/Payment/PaymentApplier.php` — créé
- `src/Service/Payment/PaymentAvailability.php` — créé
- `src/Service/Payment/PaymentBlockedException.php` — créé
- `src/Service/Payment/PaymentCapture.php` — créé
- `src/Service/Payment/PaymentInitiator.php` — créé
- `src/Service/Payment/Stripe/StripeAutomaticRefunder.php` — créé
- `src/Service/Payment/Stripe/StripeCheckoutCompletedHandler.php` — créé
- `src/Service/Payment/Stripe/StripeCheckoutCompletedPayload.php` — créé
- `src/Service/Payment/Stripe/StripeEventRecorder.php` — créé
- `src/Service/Payment/Stripe/StripePendingRefundRetrier.php` — créé
- `src/Webhook/StripeRequestParser.php` — créé
- `templates/email/order_payment_refunded.html.twig` — créé
- `tests/Admin/OrderCancelStripeSessionTest.php` — créé
- `tests/Admin/OrderRefundGatewayTest.php` — créé
- `tests/Controller/CheckoutReturnTest.php` — créé
- `tests/Controller/OrderPaymentStartTest.php` — créé
- `tests/Entity/StripeProcessedEventTest.php` — créé
- `tests/Payment/PaymentFailureReasonTest.php` — créé
- `tests/Payment/PaymentGatewayRegistryTest.php` — créé
- `tests/Payment/PaymentGatewaySelectionTest.php` — créé
- `tests/Payment/Stripe/StripeCheckoutSessionFactoryTest.php` — créé
- `tests/Payment/Stripe/StripeInstanceTest.php` — créé
- `tests/Payment/Stripe/StripePaymentGatewayTest.php` — créé
- `tests/Payment/Stripe/StripePhpApiHttpTest.php` — créé
- `tests/Payment/Stripe/StripePhpApiTest.php` — créé
- `tests/Service/Payment/StripePendingRefundRetrierTest.php` — créé
- `tests/Support/InMemoryStripeApi.php` — créé
- `tests/Support/StripeWebhookTrait.php` — créé
- `tests/Webhook/StripeRequestParserTest.php` — créé
- `tests/Webhook/StripeWebhookSmokeTest.php` — créé
- `tests/Webhook/StripeWebhookTest.php` — créé
- `tests/Webhook/WebhookMessengerRoutingTest.php` — créé
- `documentation-dev/2026-12-14_02-10_Paiement-Stripe-mode-test.md` — créé

## Résumé des changements

- **Passerelles** : `APP_PAYMENT_GATEWAY` = `fake` (défaut) | `stripe`, sélection par `PaymentGatewayRegistry` ; remboursement par la passerelle qui a encaissé (`orders.payment_provider`). Factice inchangée, en 404 quand Stripe est actif.
- **Démarrage** : POST `app_order_pay` (4 langues, CSRF, voters, limiteur `payment_start` 10/15 min), Checkout Session hébergée, carte seule, capture immédiate, une ligne par article, `customer_email`, expiration = min(échéance − 15 min, +24 h), refus sous 31 min, `ORDER_PAYMENT_TTL` ≥ PT1H avec Stripe, plafond Stripe 999 999,99 €, URL `https://checkout.stripe.com/` seule acceptée.
- **Webhook** `/webhook/stripe` (Webhook + RemoteEvent) : signature vérifiée, 256 Kio max (nginx et PHP), charge utile réduite, transport `stripe_webhooks` (6 réessais espacés), seule source de vérité ; idempotence par `stripe_processed_events` sous verrou de commande ; contrôles instance, livemode, métadonnée, montant, devise.
- **Remboursements automatiques** (clé `refund-{pi}`, liste préalable des remboursements) si paiement tardif, commande annulée, stock épuisé, déjà payée ou montant incohérent, avec email traduit ; commande inconnue ou session incohérente → `manual_review`, sans remboursement (P1) ; reprise planifiée `app:stripe:retry-pending-refunds`.
- **Back-office** : remboursement via la passerelle (A10), annulation qui expire la session Stripe, affichage du moyen de paiement.
- **Infra** : `stripe-cli` optionnel (profil `stripe`, `.env.stripe-cli.local`, réseau isolé), CSP, Caddy, `zend.exception_ignore_args`.
- Points d'audit antérieurs clos : M3, B2, A10.

## Raison

Étape 3 Stripe (feuille de route « Suite après la traduction », point 5), selon le plan validé par l'utilisateur (D1 à D15).

## Vérification

`verificateur` : **OK** — PHPUnit 1347 tests, 9467 assertions, 0 échec, 0 sauté (21 min 29 s) ; `lint:container`, `lint:twig`, `lint:yaml`, `lint:translations`, `check-translations.sh` ; `doctrine:schema:validate` dev et test ; migrations à jour ; PHPStan 0 ; PHP-CS-Fixer 0 ; `composer validate --strict`, `composer audit` sans vulnérabilité ; trois configurations compose valides ; aucune vraie clé dans le diff. Ajout ultérieur de `APP_STRIPE_INSTANCE` dans `compose.prod.yaml` revalidé (`config -q`).

Aucun appel réel à Stripe n'a été fait (pas de clé) : le parcours complet avec la page Checkout et `stripe listen` reste à essayer par l'utilisateur.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise », « À faire », « Décisions » (ADR 0010, par l'architecte), « Points ouverts » (B2 clos).

## Message de commit proposé

```
feat: paiement Stripe en mode test (Checkout hébergé, webhook signé, remboursements) — ADR 0010
```
