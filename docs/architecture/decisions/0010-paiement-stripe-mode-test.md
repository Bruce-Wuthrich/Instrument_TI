# ADR 0010 — Paiement Stripe en mode test (Checkout hébergé, webhook signé, remboursements)

- **Statut** : acceptée (décisions D1 à D15 de l'utilisateur du 2026-12-13 ; choix complémentaires de l'architecte signalés « (choix architecte) »)
- **Date** : 2026-12-13
- **Auteur** : agent `architecte`
- **Complète** : ADR 0002 (conventions du modèle), ADR 0005 (workflow `order_process`, garde `pay`, verrous), ADR 0006 (routes localisées, `access_control` par nom de route, paramètres de requête non traduits), ADR 0007 (échéance de paiement, annulation automatique, worker)
- **Clôt** : points d'audit **M3** (étape 10 : confirmation par webhook signé, montant et devise, idempotence, retrait de `$issue`), **B2** (motif de passerelle utilisé comme clé ICU) et **A10** (remboursement via `PaymentGatewayInterface::refund()`)
- **Branche** : `feature_20_stripe_test`, empilée sur `feature_19_modification_profil`

## Contexte

CLAUDE.md §4.4 impose une passerelle factice par défaut et une architecture extensible derrière `PaymentGatewayInterface`, pour basculer vers Stripe Test Mode « via le composant `Webhook` de Symfony sans toucher aux contrôleurs ». C'est le point 5 (dernier) de la feuille de route du 2026-12-10.

État du code au 2026-12-13 (branche `feature_20_stripe_test`, sur `e34e85d`) :

- `PaymentGatewayInterface` : `initiate(Order): string` (URL) et `confirm(Order, string $issue): PaymentResult`. Seule implémentation : `FakePaymentGateway`, figée par `#[AsAlias(PaymentGatewayInterface::class)]`.
- `PaymentProcessor::process(Order, string $issue)` : appelle `confirm()`, puis, en cas de succès, une transaction (verrou `PESSIMISTIC_WRITE` sur la commande puis sur les produits par UUID croissant, relecture du statut, `can('pay')`, `setPaymentReference()`, `apply('pay')`) ; l'email de confirmation est mémorisé par `OrderPaidSubscriber` (`completed.pay` : stock, `paidAt`) et envoyé après le commit (`OrderConfirmationMailer::sendPending()`).
- `PaymentResult::failure(string $reason)` : le motif est passé tel quel à `TranslatableMessage` (« affiché tel quel s'il est inconnu ») : c'est le point **B2**.
- Garde `pay` (`OrderGuardSubscriber`) : échéance (`OrderPaymentDeadline::isPassed()`, horloge **courante**), produit existant, publié, stock suffisant. Voter `ORDER_PAY` (statut + échéance).
- `FakePaymentSwitchListener` (404 sur `app_fake_payment*` si `APP_FAKE_PAYMENT_ENABLED=0`), `PaymentRateLimitListener` (`app_checkout`, `app_fake_payment_issue`, 10/min par utilisateur), variable Twig globale `fake_payment_enabled`, bouton « Payer » = lien GET vers `app_fake_payment`.
- `OrderTransitionHandler` (back-office) : `refund` applique la transition **sans aucun appel à une passerelle** (point **A10**).
- Messenger : transport `async` (doctrine, 3 réessais), `failed` ; service `worker` (dev et préprod) sur `async scheduler_default` ; tout en `sync` en test.
- En-têtes nginx (dev et préprod) : `Content-Security-Policy: … form-action 'self'` **appliquée** (pas seulement Report-Only).
- Non installés : `symfony/webhook`, `symfony/remote-event`, `stripe/stripe-php`. `symfony/clock`, `symfony/scheduler`, `symfony/http-client` le sont.
- Plafonds de montants : prix d'un produit ≤ 5 M€, total de commande ≤ 20 M€ (décision M1 du 2026-12-04).

## Décision

### 1. Parcours retenu (D1, D3, D5)

- **Stripe Checkout Session hébergée** : le client est redirigé vers la page de paiement de Stripe ; aucun Stripe.js, aucun formulaire de carte chez nous. **Mode test uniquement.**
- **Capture immédiate** (comportement par défaut de Checkout en `mode: payment`, aucun `capture_method: manual`).
- **Carte seulement** : `payment_method_types: ['card']`. Conséquence : le paiement est synchrone, `checkout.session.completed` arrive avec `payment_status: paid` ; les événements `async_payment_*` ne sont pas traités.

### 2. Choix de la passerelle active (D2)

- Nouvelle enum `App\Payment\PaymentProvider: string` : `Fake = 'fake'`, `Stripe = 'stripe'`.
- Variable `APP_PAYMENT_GATEWAY` (`fake` par défaut dans `.env`), paramètre `app.payment_gateway: '%env(enum:App\Payment\PaymentProvider:APP_PAYMENT_GATEWAY)%'` : une valeur inconnue fait échouer la résolution du paramètre (erreur claire, jamais de repli silencieux).
- `#[AsAlias]` **retiré** de `FakePaymentGateway`. Les deux passerelles portent `#[AsTaggedItem(index: 'fake' | 'stripe')]` et l'interface `#[AutoconfigureTag('app.payment_gateway')]`.
- Nouveau service `App\Payment\PaymentGatewayRegistry` (choix architecte) : `#[AutowireLocator('app.payment_gateway')]` (locator **paresseux** : la passerelle Stripe n'est jamais construite tant qu'elle n'est pas demandée) + paramètre `app.payment_gateway`. Méthodes :
  - `active(): PaymentGatewayInterface` — passerelle des **nouveaux** paiements ;
  - `activeProvider(): PaymentProvider` ;
  - `for(PaymentProvider $provider): PaymentGatewayInterface` — passerelle qui a **encaissé** une commande (remboursement).
- `config/services.yaml` : `App\Payment\PaymentGatewayInterface: { factory: ['@App\Payment\PaymentGatewayRegistry', 'active'] }`. Les services qui démarrent un paiement injectent l'interface ; ceux qui remboursent injectent le registre.
- Le comportement de la passerelle factice ne change pas (3 boutons, CSRF par issue, limiteur, interrupteur `APP_FAKE_PAYMENT_ENABLED`).

### 3. Nouvelle forme de `PaymentGatewayInterface` (M3, B2)

```php
interface PaymentGatewayInterface
{
    public function provider(): PaymentProvider;

    /**
     * Démarre une tentative de paiement et renvoie l'URL de redirection (interne pour la passerelle factice,
     * page hébergée pour Stripe). N'applique jamais la transition `pay`.
     *
     * @throws PaymentUnavailableException paiement impossible maintenant (motif en liste blanche)
     */
    public function initiate(Order $order): string;

    /**
     * Rembourse intégralement le paiement encaissé de la commande et renvoie la référence du remboursement.
     *
     * @throws PaymentRefundException refus ou panne de la passerelle (la transition `refund` ne doit pas être appliquée)
     */
    public function refund(Order $order): string;

    /** Rend caduque la tentative en cours, au mieux (aucune exception) : expiration de la session Stripe, rien pour la factice. */
    public function abandon(Order $order): void;
}
```

- **`confirm()` et `$issue` sortent de l'interface** (M3). `FakePaymentGateway::confirm(Order $order, string $issue): PaymentResult` reste une méthode **propre à la passerelle factice**, appelée seulement par le chemin factice (§4). Avec Stripe, la confirmation vient **exclusivement** du webhook signé (§8).
- `FakePaymentGateway::refund()` : succès immédiat, aucun appel, référence `FAKE-REFUND-` + 16 caractères hexadécimaux aléatoires (`random_bytes`). `abandon()` : ne fait rien.
- **B2 — liste blanche des motifs** : nouvelle enum `App\Payment\PaymentFailureReason: string` (`Declined = 'declined'`, `DeclinedGeneric = 'declined_generic'`, `TooLate = 'too_late'`, `AmountTooHigh = 'amount_too_high'`, `ProviderUnavailable = 'provider_unavailable'`) avec `translationKey(): string` (`payment.declined`, `payment.declined_generic`, `payment.unavailable.too_late`, `payment.unavailable.amount_too_high`, `payment.unavailable.provider`). `PaymentResult::failure(PaymentFailureReason $reason)` et `PaymentUnavailableException::$reason` sont typés par l'enum : **aucune chaîne venant d'une passerelle n'atteint jamais le traducteur**. Le commentaire « affiché tel quel s'il est inconnu » disparaît.
- Nouvelles exceptions dans `App\Payment\` : `PaymentUnavailableException` (porte `PaymentFailureReason`), `PaymentRefundException` (porte un code court non sensible, ex. code d'erreur Stripe, et `bool $transient`).

### 4. Application d'un paiement : `PaymentApplier` commun, deux chemins

Extraction (choix architecte) d'un service `App\Service\Payment\PaymentApplier`, sans transaction propre, **à appeler dans une transaction** :

- `lockOrderAndProducts(Order $order): void` — code actuel de `PaymentProcessor::lock()` (commande, puis produits par UUID croissant, `refresh` + `PESSIMISTIC_WRITE`) ;
- `apply(Order $order, PaymentCapture $capture): PaymentProcessingResult` — statut ≠ `pending_payment` → `alreadyHandled` ; `can('pay')` faux → blocages (avec `expired` si `order_payment_expired`, comportement ADR 0007 conservé) ; sinon `Order::recordPayment($capture->provider, $capture->reference, $capture->stripeCheckoutSessionId)` puis `apply('pay')`.
- `PaymentCapture` : `readonly` (`PaymentProvider $provider`, `string $reference`, `?string $stripeCheckoutSessionId = null`).
- `PaymentProcessingResult` reçoit `list<string> $blockerCodes` (codes des `TransitionBlocker`), pour que le chemin Stripe déduise le motif de remboursement sans relire les messages.

Chemins :

- **Factice** : `PaymentProcessor` injecte désormais `FakePaymentGateway` (classe concrète) et le registre. `process(Order, string $issue)` refuse (`\LogicException`) si la passerelle active n'est pas `fake` (défense en profondeur, en plus du §6). Succès → transaction { `lockOrderAndProducts` ; `apply(PaymentCapture(Fake, référence))` } → `sendPending()` après commit / `reset()` sur erreur (inchangé). `cancel()` inchangé.
- **Stripe** : `StripeCheckoutCompletedHandler` (§8) utilise les mêmes deux méthodes dans sa propre transaction (qui enregistre aussi l'événement traité).
- `OrderPaidSubscriber` est **inchangé** : stock, `paidAt`, email mémorisé ; le workflow et `workflow.order_process.completed.pay` restent l'unique chemin vers `paid`.

### 5. Démarrage du paiement : route POST commune

- Nouveau contrôleur `App\Controller\OrderPaymentController` (`#[IsGranted('ROLE_USER')]`, `#[IsGranted(OrderVoter::VIEW, …, statusCode: 404)]`) :
  - route **`app_order_pay`**, **POST seulement**, chemins `fr /commande/{id}/paiement`, `en /order/{id}/payment`, `es /pedido/{id}/pago`, `nl /bestelling/{id}/betaling`, `id` en `Requirement::UUID_V7`. Le nom commence par `app_order_` : déjà couvert par l'`access_control` existant (ADR 0006, R1), aucune modification de `security.yaml` pour cette route ;
  - CSRF `order_pay_{uuid}` ; voter `ORDER_PAY` (sinon même `notPayable()` que `FakePaymentController`, à extraire dans un petit service ou trait partagé) ;
  - délègue à `App\Service\Payment\PaymentInitiator::start(Order): string`, puis `redirect($url, 303)` ; `PaymentUnavailableException` → flash `error` (clé de l'enum) et redirection vers `app_order_show`.
- `PaymentInitiator::start()` (choix architecte) :
  1. `PaymentAvailability::isAvailable()` faux → `NotFoundHttpException` (cas factice désactivé) ;
  2. pré-contrôle **non autoritaire** `can($order, 'pay')` : si bloqué (stock, produit retiré, échéance), flash des blocages traduits et pas de session créée (évite des débits suivis de remboursements évidents) ; la garde sous verrou du webhook reste l'autorité ;
  3. `$gateway->initiate($order)`.
- Limiteur : nouveau `payment_start` (`sliding_window`, 10 par 15 minutes) ajouté au `match` de `PaymentRateLimitListener` pour `app_order_pay` (clé utilisateur, 429 identique).
- `App\Service\Payment\PaymentAvailability::isAvailable(): bool` = `stripe` actif, ou `fake` actif **et** `APP_FAKE_PAYMENT_ENABLED`. Variable Twig globale `payment_available` (remplace `fake_payment_enabled` dans `config/packages/twig.yaml` ; `order/show.html.twig` mis à jour).
- `order/show.html.twig` : le bouton « Payer » devient un **formulaire POST** vers `app_order_pay` avec le jeton CSRF et **`data-turbo="false"`** (indispensable : Turbo Drive soumet en `fetch()` et ne peut pas suivre une redirection vers un autre domaine). Avec la passerelle factice, `initiate()` renvoie `app_fake_payment` : le parcours factice garde ses trois boutons ; la route GET `app_fake_payment` reste accessible directement.

### 6. Interrupteurs et écouteurs existants

- `FakePaymentSwitchListener` : 404 sur `app_fake_payment*` si `APP_FAKE_PAYMENT_ENABLED=0` **ou** si la passerelle active n'est pas `fake`. Sans cela, avec Stripe actif, un client pourrait marquer sa commande payée par le bouton « Simuler succès ».
- `PaymentRateLimitListener` : ajout de `app_order_pay` (§5). La route du webhook n'est **pas** limitée par l'application (une limite par IP pourrait refuser les réessais légitimes de Stripe) ; la protection est la signature et la taille maximale (§7).

### 7. Webhook : composants `Webhook` + `RemoteEvent` (D6)

- `composer require symfony/webhook:7.4.* symfony/remote-event:7.4.*` ; la recette Flex crée `config/routes/webhook.yaml` (à vérifier : import du routage `webhook` de FrameworkBundle avec `prefix: /webhook`). Route **`_webhook_controller`**, chemin **`/webhook/stripe`** : **hors préfixe de langue** (import distinct de `controllers_public`), hors `/admin`.
- `config/packages/webhook.yaml` :

  ```yaml
  framework:
      webhook:
          routing:
              stripe:
                  service: App\Webhook\StripeRequestParser
                  secret: '%env(STRIPE_WEBHOOK_SECRET)%'
  ```

- `security.yaml` : pare-feu **`webhook`** placé avant `main` : `pattern: ^/webhook/`, `security: false` (aucune session, aucun jeton, aucun CSRF ; l'authenticité vient de la signature). Aucune règle `access_control`.
- **`App\Webhook\StripeRequestParser`** (étend `AbstractRequestParser`) :
  - `getRequestMatcher()` : `POST` + `IsJsonRequestMatcher` + en-tête `Stripe-Signature` présent ;
  - taille du corps > **256 Kio** → `RejectWebhookException(413)` (choix architecte ; aucune modification nginx) ;
  - secret vide, ne commençant pas par `whsec_` ou contenant `FAUX` → rejet 406 et `warning` « STRIPE_WEBHOOK_SECRET non configuré » (pas de vérification avec un secret factice) ;
  - vérification de signature par `StripeApi::verifyWebhookEvent($payload, $signatureHeader, $secret)` (SDK, tolérance par défaut de 300 s, aucun appel réseau) ; échec → `RejectWebhookException(406, 'Signature invalide.')`, journal `warning` **sans** corps ni en-tête ;
  - renvoie un `RemoteEvent(name: type Stripe, id: identifiant d'événement evt_…, payload: …)` dont la **charge utile est réduite** aux seuls champs utiles, pour tous les types signés (y compris non traités : charge utile vide) afin de répondre 2xx et d'éviter les réessais inutiles de Stripe. Charge utile de `checkout.session.completed` : `livemode` (bool), `created` (int), `session_id`, `mode`, `payment_status`, `amount_total` (int), `currency`, `client_reference_id`, `metadata_order_id`, `payment_intent` (identifiant). **Jamais** `customer_details`, email, adresse ni le JSON brut : c'est ce qui sera sérialisé dans `messenger_messages`.
- Le `WebhookController` de Symfony envoie un `ConsumeRemoteEventMessage` sur le bus : `messenger.yaml` route `Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage: async` (worker) ; **`sync` dans `when@test`**. La réponse HTTP (202) part dès que le message est en file : Stripe n'attend jamais le traitement.
- **`App\RemoteEvent\StripeWebhookConsumer`** (`#[AsRemoteEventConsumer('stripe')]`, implémente `ConsumerInterface`) : aiguillage par nom d'événement :
  - `checkout.session.completed` → `StripeCheckoutCompletedHandler` (§8) ;
  - tout autre type (dont `checkout.session.expired`) → enregistré `ignored`, journal `info`. L'expiration d'une session ne modifie pas la commande (D7).
- Le webhook reste actif **quelle que soit** `APP_PAYMENT_GATEWAY` (choix architecte) : un paiement Stripe démarré avant un retour à `fake` doit encore être appliqué ou remboursé.

### 8. Traitement de `checkout.session.completed` (D6, D8, D10)

`App\Service\Payment\Stripe\StripeCheckoutCompletedHandler::handle(RemoteEvent $event): void`.

**8.1 Contrôles sans base** (charge utile signée) :

| Condition | Issue |
|-----------|-------|
| `livemode` vrai | `ignored`, journal `error` (mode test seulement ; jamais de remboursement en production depuis ce code) |
| `metadata_order_id` absent | `ignored`, journal `warning` (session non créée par l'application, ex. `stripe trigger`) |
| `metadata_order_id` ≠ `client_reference_id`, ou pas un UUIDv7 | remboursement **sans email**, motif `amount_mismatch` (incohérence de session), aucune commande modifiée — choix architecte : toute session portant notre métadonnée a été créée avec notre clé, donc l'argent est à rendre |
| `mode` ≠ `payment` ou `payment_status` ≠ `paid` | `ignored`, journal `warning` |
| `currency` ≠ `strtolower($order->getCurrency())` (`eur`) | remboursement `amount_mismatch` |

**8.2 Transaction** (`wrapInTransaction`, aucune exception volontaire à l'intérieur) :

1. `PaymentApplier::lockOrderAndProducts($order)` — commande introuvable : enregistrement `refund_pending`, motif `order_not_found`, sans verrou (contrainte unique en filet de sécurité). **Le verrou de la commande sérialise tous les événements d'une même commande**, donc la recherche suivante est sans course.
2. Recherche de l'événement par `event_id` dans `stripe_processed_events` : absent → création ; présent avec une issue finale (`applied`, `ignored`, `refunded`, `refund_failed`) → **rien** (idempotence : redélivrance Stripe ou réessai Messenger) ; présent en `refund_pending` → aller directement au remboursement (8.3).
3. `amount_total` ≠ `$order->getTotalInCents()` → `refund_pending`, `amount_mismatch`.
4. Commande déjà `paid`/`shipped`/`refunded` avec `paymentReference` = ce `payment_intent` → `ignored` (même paiement déjà appliqué, **jamais** remboursé).
5. Sinon `PaymentApplier::apply($order, new PaymentCapture(Stripe, $paymentIntentId, $sessionId))` :
   - appliqué → `applied` ;
   - `alreadyHandled` : statut `cancelled` → `refund_pending`, motif `order_cancelled` ; statut payé par un autre paiement → `already_paid` ;
   - bloqué avec `order_payment_expired` → `expired` ; autres blocages (stock, produit dépublié ou supprimé) → `out_of_stock`.
6. Commit. Puis, si appliqué : `OrderConfirmationMailer::sendPending()` (email depuis le worker, après commit) ; en cas d'exception : `reset()` puis relance (Messenger réessaie).

**8.3 Remboursement automatique** (D4, D10), **après le commit**, par `App\Service\Payment\Stripe\StripeAutomaticRefunder` :

- `StripeApi::refundPaymentIntent($paymentIntentId, $orderId)` avec la clé d'idempotence **`refund-{payment_intent}`** et des paramètres **toujours identiques** (`payment_intent`, `metadata.order_id`), quel que soit le chemin (automatique ou back-office) : Stripe ne rembourse jamais deux fois le même paiement, même après réessai. L'erreur Stripe « déjà remboursé » (`charge_already_refunded`) est traitée comme un succès.
- Succès → courte transaction : issue `refunded`, `refund_id`, puis email au client (§9) si la commande existe ; journal `warning` (commande, session, intention de paiement, motif).
- Panne transitoire (réseau, 5xx, 429) → issue laissée en `refund_pending`, journal `error`, exception relancée : **Messenger réessaie** (3 fois), puis transport `failed` (`messenger:failed:retry` reprend le remboursement grâce à `refund_pending`).
- Refus définitif (4xx hors « déjà remboursé ») → issue `refund_failed`, journal `critical`, `UnrecoverableMessageHandlingException` (pas de réessai) : traitement manuel dans le tableau de bord Stripe.
- La commande **ne passe jamais en `paid`** dans ces cas ; une commande restée `pending_payment` (stock épuisé) reste payable jusqu'à son échéance, puis est annulée par l'ADR 0007.

**8.4 Échéance et délai de livraison du webhook.** La garde `pay` compare l'échéance à l'heure **du traitement** (le workflow ne transmet pas de contexte aux gardes). La session expire 15 minutes avant l'échéance (§10) : cette marge absorbe le délai normal de livraison et de traitement. Si le worker est arrêté plus longtemps, un paiement fait à temps peut être remboursé (client prévenu par email) : limite acceptée et documentée.

**Interaction avec l'ADR 0007** : `ExpiredOrderCanceller` et le webhook verrouillent la commande en premier ; si l'annulation passe d'abord, le webhook voit `cancelled` et rembourse ; si le paiement passe d'abord, la tâche voit `paid` et ignore la commande.

### 9. Email « paiement remboursé » (D10 — choix architecte : un email simple et traduit)

- **Pourquoi un email** : le client a été débité ; Stripe n'envoie aucun reçu en mode test et la commande n'affiche pas ce paiement. Sans email, il croirait sa commande payée ou son argent perdu.
- `App\Service\Payment\OrderPaymentRefundedMailer::send(Order $order, AutoRefundReason $reason)` : après le commit du remboursement, langue `Order::getLocale()`, gabarit `templates/email/order_payment_refunded.html.twig`, contexte **scalaire** (prénom, référence de commande, montant formaté par `PriceFormatter`, motif). Échec d'envoi journalisé (classe et code seulement), sans effet sur le remboursement.
- Message : le paiement n'a pas pu être appliqué à la commande et a été **intégralement remboursé** ; délai bancaire de quelques jours ; une phrase selon le motif (ICU `select` sur `expired`, `cancelled`, `out_of_stock`, `already_paid`, `other`). `amount_mismatch` utilise `other`. **Aucun email** pour `order_not_found` (aucun destinataire fiable : on ne lit pas l'email de la session Stripe).
- Clés `email.payment_refunded.*` dans les 4 catalogues.
- Le remboursement **depuis le back-office** (§11) n'envoie pas d'email (comportement actuel de `refund` conservé).

### 10. Création de la session Stripe (D7, D9, D12, D13)

`App\Payment\Stripe\StripePaymentGateway::initiate(Order $order): string` :

1. **Configuration** (vérifiée au premier usage, `StripeConfigurationException`, une `\LogicException` non attrapée, donc erreur 500 explicite et journalisée) : clé (§12) et `OrderPaymentDeadline::ttlInSeconds() >= 3600` (« Avec APP_PAYMENT_GATEWAY=stripe, ORDER_PAYMENT_TTL doit valoir au moins PT1H »). `OrderPaymentDeadline` reçoit pour cela un accesseur public `ttlInSeconds(): int`.
2. **Montants (D12)** : un `line_item` par `OrderItem` : `price_data.currency = 'eur'`, `price_data.unit_amount = unitPriceInCents` (int), `price_data.product_data.name = productName` (instantané, langue de la commande), `quantity`. **Σ unit_amount × quantity doit égaler `totalInCents`**, sinon `\LogicException` (invariant cassé, aucune session créée). Total > **99 999 999 centimes** (plafond d'un paiement Stripe en EUR, constante `StripePaymentGateway::MAX_AMOUNT_IN_CENTS`, à revérifier dans la documentation Stripe à l'implémentation) → `PaymentUnavailableException(AmountTooHigh)`. Aucune image (URL locales inaccessibles à Stripe).
3. **Expiration (D9)**, horloge injectée : `expiresAt = min(échéance − 900 s, maintenant + 86 400 s)` ; si `expiresAt < maintenant + 1 860 s` (30 min exigées par Stripe + 1 min de marge pour l'écart d'horloge et la latence) → `PaymentUnavailableException(TooLate)`. Constantes `DEADLINE_MARGIN_SECONDS = 900`, `MIN_SESSION_LIFETIME_SECONDS = 1860`, `MAX_SESSION_LIFETIME_SECONDS = 86400`.
4. **Session précédente (D7)** : si `stripeCheckoutSessionId` est renseigné, `StripeApi::expireCheckoutSession()` au mieux (`abandon()`) : erreur (déjà terminée, déjà expirée, panne) journalisée en `info`/`warning`, jamais bloquante. Si cette ancienne session a quand même été payée, le webhook appliquera le premier paiement et **remboursera** le second (`already_paid`).
5. Paramètres de `StripeApi::createCheckoutSession()` (le service `StripeCheckoutSessionFactory`, choix architecte, construit un objet `CheckoutSessionRequest` testable sans réseau) :
   - `mode: payment`, `payment_method_types: ['card']`, `line_items` (2), `expires_at` (3) ;
   - `client_reference_id` = UUID de la commande ; `metadata.order_id` = même UUID ; `payment_intent_data.metadata.order_id` = même UUID (traçabilité côté Stripe) ;
   - `customer_email` = email **courant** du client (D13) ;
   - `locale` = langue de la commande (`fr`, `en`, `es`, `nl`, toutes prises en charge par Checkout) ;
   - `success_url` = URL **absolue** de `app_order_show` dans la langue de la requête + `?payment=return` ; `cancel_url` = idem + `?payment=cancelled` (paramètres non traduits, ADR 0006) ; générées par `PublicUrlGenerator` (`DEFAULT_URI`, ADR 0008).
6. L'URL renvoyée par Stripe doit commencer par `https://checkout.stripe.com/` (sinon `PaymentUnavailableException(ProviderUnavailable)`) : pas de redirection ouverte.
7. **Enregistrement** : courte transaction, verrou de la commande, relecture : toujours `pending_payment` → `Order::attachStripeCheckoutSession($sessionId)` ; sinon (payée ou annulée entre-temps) → expiration au mieux de la nouvelle session et `PaymentUnavailableException(ProviderUnavailable)` remplacée côté contrôleur par le flash `payment.flash.not_pending`.
8. Erreur API à la création → `PaymentUnavailableException(ProviderUnavailable)`, journal `warning` (code d'erreur Stripe seulement).

### 11. Retour sur le site (D8) et remboursement du back-office (D11)

- **`success_url` n'applique rien.** `CheckoutController::show()` lit `#[MapQueryParameter] ?string $payment` (valeurs `return` | `cancelled`, toute autre valeur ignorée) et, **seulement si la commande est encore `pending_payment`**, passe au gabarit :
  - `return` → bandeau `order.payment.confirming` (« Paiement en cours de confirmation… ») + **lien** « Actualiser » vers la même page (`order.payment.refresh`) ; ni `fetch()`, ni JavaScript, ni rafraîchissement automatique (accessibilité, CSP) ;
  - `cancelled` → bandeau `order.payment.not_completed` (« Paiement non finalisé ; vous pouvez réessayer avant l'échéance »).
  Une commande déjà payée s'affiche normalement (statut « Payée »).
- **Back-office (D11, clôt A10)** : `OrderTransitionHandler` injecte `PaymentGatewayRegistry`. Pour `refund` :
  1. `can($order, 'refund')` sans verrou (échec rapide) ;
  2. `paymentProvider` nul → `OrderTransitionException` (« Moyen de paiement inconnu : remboursement impossible ») ;
  3. `$reference = $registry->for($order->getPaymentProvider())->refund($order)` **hors transaction** (appel réseau) ; Stripe : `refundPaymentIntent(paymentReference, orderId)` avec la même clé `refund-{payment_intent}` (§8.3) ; `PaymentRefundException` → `OrderTransitionException` (« Le remboursement a été refusé par Stripe (code …) : la commande n'a pas été modifiée. ») : **transition non appliquée**, flash `danger` ;
  4. transaction existante (verrou, `can`, `Order::recordRefund($reference)`, `apply('refund')`) ; si la transition est devenue impossible (remboursement concurrent), message « déjà remboursée » : la clé d'idempotence garantit un seul remboursement ;
  5. journal d'audit enrichi de `refund_reference`. Message de succès : « La commande a été remboursée (référence …) ; le stock n'est pas remis en vente automatiquement. »
- **Annulation par l'admin** (`cancel`) : après le commit, `abandon()` de la passerelle active pour expirer au mieux une session Stripe ouverte (choix architecte) ; un paiement arrivé malgré tout est remboursé (`order_cancelled`).

### 12. Encapsulation du SDK (D15), clés et version d'API

- `composer require stripe/stripe-php` (contrainte `^` sur la version majeure installée, notée dans `composer.json`).
- Interface **`App\Payment\Stripe\StripeApi`** (types applicatifs seulement, aucun objet du SDK n'en sort) :
  - `createCheckoutSession(CheckoutSessionRequest $request): CreatedCheckoutSession` (`id`, `url`) ;
  - `expireCheckoutSession(string $sessionId): void` ;
  - `refundPaymentIntent(string $paymentIntentId, string $orderId): string` (identifiant du remboursement ; `StripeApiException` avec `code` et `transient`, « déjà remboursé » renvoyé comme succès) ;
  - `verifyWebhookEvent(string $payload, string $signatureHeader, string $secret): VerifiedStripeEvent` (`id`, `type`, `livemode`, `created`, `array $object`) ; `InvalidStripeSignatureException` sinon.
- **`StripePhpApi`** : `\Stripe\StripeClient` créé **paresseusement** au premier appel réseau, avec `stripe_version` = constante `StripePhpApi::API_VERSION` **écrite en dur** (valeur de `\Stripe\Util\ApiVersion::CURRENT` du SDK installé ; un test vérifie l'égalité pour qu'une montée de version du SDK soit une décision explicite), `max_network_retries: 2` (le SDK ajoute alors ses clés d'idempotence), délais courts (connexion 5 s, requête 15 s) au lieu des 80 s par défaut. `verifyWebhookEvent()` utilise `\Stripe\Webhook::constructEvent()` (aucun réseau, aucune clé secrète).
- **Contrôle de la clé** (au premier appel réseau, `StripeConfigurationException`) : doit commencer par `sk_test_` ou `rk_test_` ; `sk_live_`/`rk_live_` **refusées** (mode test seulement) ; clé vide ou contenant `FAUX` refusée avec le message « Renseignez STRIPE_SECRET_KEY dans .env.local ».
- **Implémentation de test** `App\Tests\Support\InMemoryStripeApi` (`tests/Support/`), substituée dans `when@test` (`config/services.yaml`) : enregistre les appels et leurs paramètres, renvoie des identifiants `cs_test_…`/`re_test_…` et des URL `https://checkout.stripe.com/c/pay/…`, peut être programmée pour échouer (transitoire, définitif, « déjà remboursé ») ; `verifyWebhookEvent()` délègue à la vraie vérification du SDK (aucun réseau). **Aucun appel réseau en test.**
- **Variables** (`.env`, bloc `###> app/paiement ###`, valeurs manifestement fausses) :

  ```dotenv
  # Passerelle des nouveaux paiements : fake (défaut, banque factice) ou stripe (Stripe Test Mode).
  APP_PAYMENT_GATEWAY=fake
  # Clés Stripe de TEST uniquement (sk_test_…, whsec_…), à mettre dans .env.local, jamais ici. sk_live_ est refusée.
  STRIPE_SECRET_KEY=sk_test_FAUX_a_remplacer_dans_env_local
  STRIPE_WEBHOOK_SECRET=whsec_FAUX_a_remplacer_dans_env_local
  ```

  Vraies clés : `.env.local` de l'utilisateur, ou `secrets:set` / `.env.prod.local` en préproduction. Ni le SDK ni les journaux ne reçoivent jamais la clé ; `#[\SensitiveParameter]` sur les paramètres de clé et de secret.

### 13. Schéma (une migration)

`orders` (entité `Order`) :

| Colonne | Type | Contrainte | Rôle |
|---------|------|------------|------|
| `payment_provider` | `VARCHAR(20)` NULL, enum `PaymentProvider` | — | passerelle qui a **encaissé** (renseignée par `recordPayment()` au `pay`) ; utilisée pour le remboursement |
| `stripe_checkout_session_id` | `VARCHAR(255)` NULL | `UNIQUE uniq_orders_stripe_checkout_session_id` | dernière session créée, puis session payante |
| `refund_reference` | `VARCHAR(255)` NULL | — | référence du remboursement du back-office (`re_…` ou `FAKE-REFUND-…`) |

- **Pas de colonne `stripe_payment_intent_id`** (choix architecte) : avec Stripe, `payment_reference` (déjà `UNIQUE`) reçoit l'identifiant de l'intention de paiement `pi_…` ; `payment_provider` dit comment l'interpréter. Une seule source.
- Méthodes ajoutées à `Order` (aucune ne touche au statut) : `recordPayment(PaymentProvider, string $reference, ?string $stripeCheckoutSessionId)` (remplace `setPaymentReference()`, supprimée après mise à jour des appelants et des factories), `attachStripeCheckoutSession(string)`, `recordRefund(string)`, accesseurs.
- **Reprise des données** dans la migration : `UPDATE orders SET payment_provider = 'fake' WHERE payment_reference IS NOT NULL` (toutes les commandes payées existantes l'ont été par la passerelle factice). `OrderFactory` / fixtures : `payment_provider = fake` pour les commandes payées.

Nouvelle table `stripe_processed_events` (entité `App\Entity\StripeProcessedEvent`, choix architecte) :

| Colonne | Type | Contrainte |
|---------|------|------------|
| `id` | `uuid` (UUIDv7) | PK |
| `event_id` | `VARCHAR(255)` NOT NULL | `UNIQUE uniq_stripe_processed_events_event_id` |
| `event_type` | `VARCHAR(100)` NOT NULL | — |
| `order_id` | `uuid` NULL | FK → `orders.id` `ON DELETE RESTRICT`, index `idx_stripe_processed_events_order` |
| `checkout_session_id` | `VARCHAR(255)` NULL | — |
| `payment_intent_id` | `VARCHAR(255)` NULL | — |
| `outcome` | `VARCHAR(20)` NOT NULL, enum `StripeEventOutcome` (`applied`, `ignored`, `refund_pending`, `refunded`, `refund_failed`) | — |
| `refund_reason` | `VARCHAR(30)` NULL, enum `AutoRefundReason` (`expired`, `order_cancelled`, `out_of_stock`, `already_paid`, `amount_mismatch`, `order_not_found`) | — |
| `refund_id` | `VARCHAR(255)` NULL | — |
| `created_at`, `updated_at` | `DATETIME_IMMUTABLE` NOT NULL | — |

Aucune donnée personnelle dans cette table. Pas de purge pour l'instant (volume de démonstration).

### 14. Journaux

- Contexte autorisé : UUID de commande, identifiants Stripe (`evt_`, `cs_`, `pi_`, `re_`), type d'événement, issue, motif, code d'erreur Stripe. **Jamais** : clé, secret, en-tête `Stripe-Signature`, corps du webhook, email, adresse, objet exception du SDK (il contient le corps HTTP) : seulement `class` et `code` (même règle que l'ADR 0009, I4).
- Niveaux : `info` (paiement appliqué, événement ignoré, expiration de session), `warning` (signature invalide, remboursement automatique effectué, création de session refusée), `error` (remboursement en échec transitoire, `livemode` vrai), `critical` (refus définitif de remboursement).

### 15. Infrastructure (D14)

- **`compose.yaml`** : service `stripe-cli`, `profiles: [stripe]` (**jamais démarré par défaut**, ni par le hook SessionStart), image `stripe/stripe-cli` **épinglée** sur un tag exact (la version courante à l'implémentation), commande `listen --forward-to http://nginx/webhook/stripe --events checkout.session.completed,checkout.session.expired`, `depends_on: nginx`. La clé est lue depuis `.env.local` (`env_file` avec `required: false`) et passée au CLI par variable d'environnement (`STRIPE_API_KEY`), **jamais** en clair dans la commande ni dans `compose.yaml` ; `devops` vérifie la faisabilité (présence de `sh` dans l'image) et, à défaut, documente un fichier non versionné dédié. Le secret `whsec_` affiché par `stripe listen` est à recopier dans `STRIPE_WEBHOOK_SECRET` de `.env.local` (puis `docker compose restart php worker`).
- **CSP** : `docker/nginx/default.conf` et `docker/nginx/prod.conf` : `form-action 'self' https://checkout.stripe.com` (la redirection 303 qui suit le POST « Payer » est soumise à `form-action` dans les navigateurs Chromium).
- **Caddy (préproduction)** : si le `basic_auth` optionnel est activé, en exclure `/webhook/stripe` (Stripe ne s'authentifie pas). Webhook de préproduction déclaré dans le tableau de bord Stripe (mode test) sur `https://<hôte>/webhook/stripe`, avec la même version d'API que `StripePhpApi::API_VERSION`, événements `checkout.session.completed` et `checkout.session.expired`.
- **Worker** : rien à changer (il consomme déjà `async`) ; redémarrer après déploiement du code.

## Invariants préservés

- Statut modifié uniquement par le workflow `order_process` (`pay`, `refund`, `cancel`) ; aucun `setStatus()` ; `completed.pay` reste l'unique déclencheur du stock et de l'email de confirmation.
- Montants en centimes (`int`) partout, y compris envoyés à Stripe (`unit_amount`, comparaison `amount_total`) ; aucun `float`.
- UUIDv7 pour la nouvelle entité ; UUID dans les URL, la métadonnée Stripe et les journaux.
- Instantané `OrderItem` : nom et prix envoyés à Stripe viennent des lignes archivées, jamais du catalogue courant.
- `PaymentGatewayInterface` reste le seul point de variation ; les contrôleurs ne connaissent pas Stripe.
- Emails envoyés après le commit, jamais pour une transaction annulée.
- Verrous dans l'ordre commande → produits (aucun interblocage avec l'ADR 0007 ni le back-office) ; aucun appel réseau dans une transaction.

## Fichiers

Créés :
- `src/Payment/PaymentProvider.php`, `PaymentFailureReason.php`, `PaymentGatewayRegistry.php`, `PaymentUnavailableException.php`, `PaymentRefundException.php`
- `src/Payment/Stripe/StripeApi.php`, `StripePhpApi.php`, `StripePaymentGateway.php`, `StripeCheckoutSessionFactory.php`, `CheckoutSessionRequest.php`, `CreatedCheckoutSession.php`, `VerifiedStripeEvent.php`, `StripeApiException.php`, `InvalidStripeSignatureException.php`, `StripeConfigurationException.php`
- `src/Service/Payment/PaymentApplier.php`, `PaymentCapture.php`, `PaymentInitiator.php`, `PaymentAvailability.php`, `OrderPaymentRefundedMailer.php`
- `src/Service/Payment/Stripe/StripeCheckoutCompletedHandler.php`, `StripeAutomaticRefunder.php`
- `src/Enum/StripeEventOutcome.php`, `src/Enum/AutoRefundReason.php`
- `src/Entity/StripeProcessedEvent.php`, `src/Repository/StripeProcessedEventRepository.php`
- `src/Webhook/StripeRequestParser.php`, `src/RemoteEvent/StripeWebhookConsumer.php`
- `src/Controller/OrderPaymentController.php`
- `templates/email/order_payment_refunded.html.twig`
- `config/packages/webhook.yaml`, `config/routes/webhook.yaml` (recette)
- `migrations/VersionXXXX.php` (agent `migrations`)
- `tests/Support/InMemoryStripeApi.php`, `tests/Support/StripeWebhookTrait.php` (signature locale, bascule de passerelle) et les tests du § « Tests »

Modifiés :
- `src/Payment/PaymentGatewayInterface.php`, `FakePaymentGateway.php` (sans `#[AsAlias]`, `provider()`, `refund()`, `abandon()`), `PaymentResult.php` (enum de motif)
- `src/Service/Payment/PaymentProcessor.php`, `PaymentProcessingResult.php` (`blockerCodes`)
- `src/Service/Order/OrderPaymentDeadline.php` (`ttlInSeconds()`)
- `src/Service/Admin/OrderTransitionHandler.php` (D11, `abandon()` après `cancel`)
- `src/Entity/Order.php` (colonnes et méthodes du §13, suppression de `setPaymentReference()`)
- `src/Controller/CheckoutController.php` (`?payment=`), `FakePaymentController.php` (`notPayable()` partagé)
- `src/EventListener/FakePaymentSwitchListener.php`, `PaymentRateLimitListener.php`
- `src/Controller/Admin/OrderCrudController.php` (affichage en lecture seule : moyen de paiement, session Stripe, référence de remboursement)
- `src/Factory/OrderFactory.php` et données de démo (`payment_provider = fake` pour les commandes payées)
- `templates/order/show.html.twig` (formulaire POST, `data-turbo="false"`, bandeaux de retour)
- `config/services.yaml` (paramètre, alias par fabrique, `when@test` → `InMemoryStripeApi`), `config/packages/messenger.yaml`, `security.yaml` (pare-feu `webhook`), `rate_limiter.yaml` (`payment_start`), `twig.yaml` (`payment_available`)
- `.env` (bloc `app/paiement`), `.env.test` si nécessaire (clés de test locales factices au bon format pour les tests Stripe), `composer.json` / `composer.lock`
- `translations/messages+intl-icu.{fr,en,es,nl}.yaml`
- `compose.yaml`, `docker/nginx/default.conf`, `docker/nginx/prod.conf`, `docker/caddy/Caddyfile` (agent `devops`)
- Documentation (agent `redacteur-docs`) : `docs/architecture/overview.md` (flux Stripe, webhook, remboursements), `docs/architecture/database-schema.md`, `docs/devops/docker-setup.md` (profil `stripe`, clés de test, `stripe listen`), `docs/devops/vps-preprod.md` (webhook, variables, version d'API, `messenger:failed:*`)

## Lots

1. **Socle** (`dev-symfony`) : dépendances, `.env`, `PaymentProvider`, registre et alias par fabrique, nouvelle interface, `FakePaymentGateway` adaptée, `PaymentFailureReason` (B2), `PaymentApplier`, `PaymentProcessor` refondu, `OrderTransitionHandler` (D11, factice seulement à ce stade). Suite existante verte, comportement factice inchangé.
2. **Modèle** (`migrations`) : colonnes `orders`, entité `StripeProcessedEvent`, migration avec reprise des données, appliquée en dev et en test ; factories et fixtures.
3. **Démarrage du paiement** (`dev-symfony`) : `OrderPaymentController`, `PaymentInitiator`, `PaymentAvailability`, gabarit, écouteurs, limiteur `payment_start`, bandeaux `?payment=`.
4. **Stripe sortant** (`dev-symfony`) : `StripeApi`, `StripePhpApi`, `InMemoryStripeApi`, `StripeCheckoutSessionFactory`, `StripePaymentGateway` (D9, D12, D13, D7), remboursement Stripe du back-office.
5. **Webhook** (`dev-symfony`) : parser, consumer, `StripeCheckoutCompletedHandler`, `StripeAutomaticRefunder`, email de remboursement, routage Messenger, pare-feu.
6. **Traductions** (`dev-symfony`) : fr de référence puis en/es/nl (à relire par l'utilisateur).
7. **Infrastructure** (`devops`, en parallèle des lots 3 à 5) : `stripe-cli`, CSP `form-action`, Caddy.
8. **Tests** (`testeur`) : § « Tests ».
9. **Audit** (`auditeur-securite`, obligatoire après le paiement, CLAUDE.md §4.5).
10. **Documentation** (`redacteur-docs`), puis **`verificateur`**.

## Tests (aucun appel réseau)

Unitaires :
- `StripeRequestParserTest` : signature valide calculée localement (`t=time()`, `v1=hash_hmac('sha256', "$t.$payload", $secret)`) → `RemoteEvent` dont la charge utile ne contient que les champs du §7 (pas d'email) ; signature fausse, en-tête absent, horodatage trop ancien (> 300 s), méthode GET, corps non JSON, corps > 256 Kio, secret factice ou sans `whsec_` → rejet ; type non traité → `RemoteEvent` à charge utile vide.
- `StripeCheckoutSessionFactoryTest` / `StripePaymentGatewayTest` (`MockClock`) : lignes et somme (D12), refus si somme ≠ total, plafond 99 999 999, `expires_at` = échéance − 15 min ou maintenant + 24 h (le plus petit), refus sous 31 min, erreur de configuration si TTL < PT1H, métadonnées, `client_reference_id`, `customer_email`, `locale`, URL absolues avec `?payment=`, expiration au mieux de la session précédente (y compris en échec), URL Stripe hors `https://checkout.stripe.com/` refusée.
- `StripePhpApiTest` : `sk_live_`, `rk_live_`, clé vide ou `FAUX` refusées ; `API_VERSION` égale à `\Stripe\Util\ApiVersion::CURRENT` ; vérification de signature par le SDK sans réseau.
- `PaymentGatewayRegistryTest` : sélection selon `APP_PAYMENT_GATEWAY`, valeur inconnue en erreur, `for()` indépendant de la passerelle active.
- `PaymentFailureReasonTest` (B2) : toutes les clés existent dans les 4 catalogues ; plus aucune chaîne libre acceptée par `PaymentResult::failure()`.
- `FakePaymentGatewayTest` : `refund()` sans appel, référence `FAKE-REFUND-…`.

Intégration / fonctionnels (passerelle basculée sur `stripe` par `$_SERVER`/`$_ENV` avant `createClient()`, restaurés après ; `InMemoryStripeApi`) :
- `OrderPaymentStartTest` : POST `app_order_pay` (CSRF, voter, 303 vers `https://checkout.stripe.com/…`, session enregistrée sur la commande), formulaire avec `data-turbo="false"`, jeton invalide, commande d'un autre client (404), expirée, payée, stock épuisé (pas de session), limiteur 429, factice désactivée (404), routes `app_fake_payment*` en 404 quand Stripe est actif, dans les 4 langues.
- `StripeWebhookTest` (POST `/webhook/stripe`, transport `sync`) : paiement appliqué (statut `paid`, stock décrémenté, `paidAt`, `payment_provider = stripe`, `payment_reference = pi_…`, email de confirmation dans la langue de la commande) ; **redélivrance du même événement** sans effet ni second email ; second événement pour le même `pi_` → `ignored` sans remboursement ; signature invalide → 406 et rien en base ; `livemode` vrai, sans métadonnée, `payment_status` ≠ `paid` → `ignored` ; montant ou devise faux → remboursement `amount_mismatch` ; commande annulée (ADR 0007) → remboursement + email ; délai dépassé (`MockClock`) → remboursement `expired` ; stock épuisé → `out_of_stock`, commande restée `pending_payment` ; commande déjà payée par une autre session → `already_paid` ; commande inconnue → remboursement sans email ; panne transitoire puis redélivrance → un seul remboursement (même clé d'idempotence) et un seul email ; refus définitif → `refund_failed` ; « déjà remboursé » traité comme succès ; aucune session ni cookie émis par la réponse ; route sans préfixe de langue.
- `CheckoutReturnTest` : `?payment=return` / `cancelled` sur une commande en attente (bandeaux, lien « Actualiser », aucun effet sur le statut) ; valeur inconnue ignorée ; commande payée affichée normalement.
- `OrderTransitionHandlerTest` / `OrderTransitionTest` (D11) : factice → `refunded` + référence ; Stripe → appel avec `refund-{pi}`, `refunded` ; refus Stripe → statut inchangé, flash `danger` ; `payment_provider` nul → refus ; `cancel` → `abandon()` appelé.
- Concurrence (comme `PaymentProcessorTest`) : webhook et `ExpiredOrderCanceller` sur la même commande, dans les deux ordres.
- Non-régression : toute la suite du paiement factice, `PaymentProcessor*Test`, `OrderPaidSubscriberTest`, `TranslationParityTest`, `messenger` (routage de `ConsumeRemoteEventMessage` en `async` hors test).
- Journaux : un test vérifie qu'aucune entrée produite par le webhook ne contient la clé, le secret, l'en-tête de signature ni l'email du client.

Traductions (fr, en, es, nl) : `order.payment.confirming`, `order.payment.refresh`, `order.payment.not_completed`, `payment.unavailable.too_late`, `payment.unavailable.amount_too_high`, `payment.unavailable.provider`, `email.payment_refunded.*` (sujet, salutation, corps avec `select` sur le motif, montant, délai bancaire, signature) ; libellé du bouton « Payer » inchangé (`order.pay`).

## Alternatives écartées

- **Stripe Elements / Payment Element intégré** : exige Stripe.js, une CSP élargie (`script-src`, `frame-src`) et du JavaScript côté client, contraires à l'esprit « zéro fetch manuel » ; D1 retient la page hébergée.
- **API Payment Intents directe** : même besoin de Stripe.js pour saisir la carte.
- **Confirmation au retour sur `success_url`** (ou lecture de la session à ce moment) : URL rejouable et falsifiable, et retour jamais garanti (onglet fermé) ; le webhook signé est la seule source de vérité (D8, M3).
- **Traitement du webhook dans la requête HTTP** : plus simple, mais Stripe attend une réponse rapide et réessaie en cas de lenteur ; D6 retient le worker. Contrepartie acceptée : la marge de 15 minutes (§8.4).
- **`#[AsAlias]` fixe ou décoration selon l'environnement** : D2 impose une sélection par variable ; un alias fixe obligerait à recompiler et ne permettrait pas de rembourser avec la passerelle d'origine.
- **Appels HTTP directs (`symfony/http-client`) au lieu du SDK** : réécrire signature, réessais et idempotence ; D15 retient le SDK, encapsulé.
- **Colonne `stripe_payment_intent_id` sur `orders`** : doublon de `payment_reference` (déjà unique).
- **Table des tentatives de paiement (une ligne par session)** : la métadonnée `order_id`, la session courante et la table des événements suffisent à décider ; table supplémentaire sans usage.
- **Réutiliser la session ouverte au lieu d'en créer une nouvelle** : D7 retient une nouvelle session ; une lecture supplémentaire de l'API pour un gain nul en démonstration.
- **Remboursement dans la transaction** : appel réseau sous verrou ; un échec réseau annulerait l'enregistrement de l'événement et perdrait l'information « argent à rendre ».
- **Idempotence par la seule contrainte unique, insertion en premier** : une exception d'unicité fermerait l'`EntityManager` du worker ; le verrou de la commande pris d'abord sérialise les événements, la contrainte n'est qu'un filet.
- **Limiteur de débit sur le webhook** : risquerait de refuser les réessais de Stripe ; signature et taille maximale suffisent.
- **Pas d'email lors d'un remboursement automatique** : le client débité ne saurait pas que son argent revient.
- **Expiration de session égale à l'échéance de la commande** : aucune marge pour la livraison du webhook ; chaque paiement de dernière minute serait remboursé.
- **Autorisation puis capture différée** (au paiement, capture au `pay`) : éviterait les remboursements, mais D3 retient la capture immédiate.

## Conséquences

- Trois dépendances (`symfony/webhook`, `symfony/remote-event`, `stripe/stripe-php`), une migration, trois variables d'environnement. Le comportement par défaut (`APP_PAYMENT_GATEWAY=fake`) est identique à aujourd'hui, à deux détails près : le bouton « Payer » devient un formulaire POST et le moyen de paiement est enregistré sur la commande.
- Pour tester Stripe en local : clés de test dans `.env.local`, `APP_PAYMENT_GATEWAY=stripe`, `docker compose --profile stripe up -d stripe-cli`, secret `whsec_` recopié, `docker compose restart php worker`, carte `4242 4242 4242 4242`. Sans le worker, le paiement reste « en cours de confirmation ».
- Les commandes dont le total dépasse 999 999,99 € ne sont **pas payables par Stripe** (message traduit) alors que le catalogue accepte jusqu'à 5 M€ par produit : voir « Points ouverts ».
- Un client peut, dans de rares cas, être débité puis remboursé automatiquement (paiement tardif, stock épuisé, double paiement, worker arrêté plus de 15 minutes) ; il reçoit un email.
- Le remboursement du back-office dépend désormais de Stripe pour les commandes payées par Stripe ; un refus laisse la commande inchangée.
- Le passage à la production réelle (clés `live`) est **volontairement impossible** sans modifier le code (refus de `sk_live_` et de `livemode`) : il demandera une nouvelle ADR (TVA, reçus, litiges, 3-D Secure, conformité).
- B2, M3 et A10 sont clos ; MEMORY.md « Points ouverts » et « À faire » à mettre à jour par la session principale.

## Points ouverts (à faire trancher par l'utilisateur, non bloquants)

1. **Plafond Stripe** : accepter que les commandes > 999 999,99 € ne soient payables qu'avec la passerelle factice (proposé), ou abaisser le plafond produit / commande quand Stripe est actif ?
2. **Email de remboursement automatique** : retenu ici (simple, traduit). À confirmer, ainsi que l'absence d'email pour le remboursement du back-office.
3. **Annulation par l'administrateur** : expiration au mieux de la session Stripe ouverte (retenue), à confirmer.
4. Traductions en/es/nl des nouveaux textes à relire, comme les précédentes.

## Révision 1 (2026-12-14, après audit)

Écarts entre la décision ci-dessus et le code final de la branche `feature_20_stripe_test`. En cas de contradiction avec les sections précédentes, cette révision prévaut.

Audit `auditeur-securite` : 0 critique, 1 élevée (P1), 2 moyennes (P2, P3), 6 basses (P4 à P9), 4 informations (I1 à I4). Tous traités sauf mention contraire.

### R1. Instance émettrice et revue manuelle (P1, élevée)

- Les sessions Checkout portent une métadonnée `app_instance`, sur la session **et** dans `payment_intent_data.metadata`. Sa valeur vient de `App\Payment\Stripe\StripeInstance` : `APP_STRIPE_INSTANCE` si renseignée (filtrée `[A-Za-z0-9._-]`, 40 caractères au plus), sinon `u-` + 12 caractères du SHA-256 de `DEFAULT_URI` normalisée.
- À la réception, un événement d'une autre instance ou sans `app_instance` est enregistré `ignored`, **sans remboursement** ni email. Conséquence : les sessions créées avant ce correctif sont ignorées.
- `order_not_found` et une session incohérente sans commande de confiance ne déclenchent **plus** de remboursement automatique (contrairement au §8) : nouvel état terminal `manual_review` de `App\Enum\StripeEventOutcome` (colonne existante de `stripe_processed_events`, **aucune migration**), avec un journal `critical`. Pas d'email dans ce cas (déjà le cas pour `order_not_found`).
- Un `amount_mismatch` sur une commande connue reste remboursé automatiquement.
- Recommandation : un compte (ou sandbox) Stripe de test par environnement ; `app_instance` n'est qu'une défense supplémentaire.

### R2. Remboursements automatiques robustes (P2, moyenne ; I1)

- Les `ConsumeRemoteEventMessage` partent sur un transport dédié `stripe_webhooks` (doctrine, délai 60 s, multiplicateur 3, 6 réessais), consommé par le worker : `messenger:consume async stripe_webhooks scheduler_default` (dev et préprod).
- Avant de rembourser, la liste des remboursements du `pi_` est lue : un remboursement non échoué couvrant le montant vaut succès (I1 : on retient le remboursement existant non échoué le plus élevé).
- Reprise planifiée `app:stripe:retry-pending-refunds` (Scheduler, toutes les 15 min) : événements `refund_pending` depuis plus de 30 min, 50 au plus par passage, réservation atomique ; l'email de remboursement est alors envoyé **sans montant**.
- Exploitation : ne jamais purger la file `failed` sans consulter `stripe_processed_events`.

### R3. Autres correctifs d'audit

- **P3** : tests écrits au lot 8.
- **P4** : nginx (dev et préprod) `location = /webhook/stripe` avec `client_max_body_size 256k`.
- **P5** : dans `initiate()`, la session précédente est lue et expirée sous le verrou de la commande ; une session concurrente est expirée après l'attache ; après un paiement appliqué, l'autre session encore courante est expirée au mieux.
- **P6** : l'annulation par l'administrateur et `ExpiredOrderCanceller` expirent la session via la passerelle Stripe **quelle que soit** `APP_PAYMENT_GATEWAY` (commande démarrée avec Stripe avant un changement de configuration).
- **P7** : `stripe-cli` (`stripe/stripe-cli:v1.56.0`, profil `stripe`) lit `.env.stripe-cli.local` (ignoré par Git, `STRIPE_SECRET_KEY` seule, `sk_test_` exigée) et n'est relié qu'au réseau `stripe`, partagé avec nginx seulement.
- **P8** : remboursement admin réussi chez Stripe mais transaction locale échouée → journal `critical` et message explicite dans le back-office (français seulement).
- **P9** : rejet du webhook en 406 avec un message neutre (« Webhook rejeté. »), quel que soit le motif.
- **Bug relevé par `testeur`** : `data.object` absent → 406.
- **I4** : `zend.exception_ignore_args = On` en dev et en prod (`docker/php/dev.ini`, `prod.ini`).

### R4. Écarts d'implémentation des lots

- La variable Twig `payment_available` est le service `App\Service\Payment\PaymentAvailability` (usage : `payment_available.isAvailable`), et non un booléen.
- Nouvelles classes : `PaymentOrderNotPendingException`, `PaymentBlockedException`, `NotPayableNotifier` ; `StripeEventRecorder` et `StripeCheckoutCompletedPayload` (traitement du webhook) ; `StripePendingRefundRetrier` et `RetryPendingStripeRefundsCommand` (R2).
- Le pré-contrôle `can('pay')` s'applique aussi à la passerelle factice : le blocage est signalé dès le clic sur « Payer ».
- Les URL de retour Stripe (succès, annulation) sont générées dans la langue de la requête.
- `StripeApiException` est construite sans `previous` (l'exception du SDK, qui peut contenir la requête, n'est pas chaînée).
- Ordre des contrôles du webhook : `mode` / `payment_status` avant l'incohérence de métadonnée ; la devise est contrôlée après le chargement de la commande.
- `OrderPaymentRefundedMailer::send(Order, AutoRefundReason, ?int $amountInCents = null)`.
- Erreur transitoire = `\RuntimeException` (réessayée par Messenger). `StripeConfigurationException` : transitoire au remboursement automatique, mais code `configuration` non transitoire (`PaymentRefundException`) au remboursement du back-office.
- Secret de webhook en test : `whsec_cle_de_test_locale_sans_valeur` (le refus d'un secret contenant « FAUX » s'applique aussi en test) ; `APP_STRIPE_INSTANCE=instance-de-test` dans `.env.test`.
- Route du webhook : route Flex `/webhook/{type}` (`_webhook_controller`, `config/routes/webhook.yaml`), d'où `/webhook/stripe`.

### R5. Points ouverts mis à jour (à trancher par l'utilisateur)

1. Plafond Stripe 999 999,99 € contre 5 M€ par produit au catalogue (inchangé).
2. Email de remboursement automatique (retenu) ; absence d'email au remboursement du back-office.
3. Message P8 en français seulement (back-office).
4. Traductions en/es/nl des nouveaux textes à relire.
5. Procédure de traitement manuel des événements `manual_review` (aucun outil dédié : journal `critical` et table `stripe_processed_events`).

## Révision 2 (2026-12-14, correctifs de la revue : trois blocages)

En cas de contradiction avec les sections précédentes (dont R2 et R3/P5), cette révision prévaut. Migration `Version20261214012438` (colonnes ajoutées, reprise des remboursements existants en `succeeded`).

### STRIPE-REFUND-STATUS-001 (élevée) : seul `succeeded` finalise un remboursement

- `StripeApi::refundPaymentIntent()` renvoie un `StripeRefund` (identifiant **et** statut réel, enum `App\Payment\RefundStatus` : `succeeded`, `pending`, `requires_action`, `failed`, `canceled` ; statut inconnu traité comme `pending`). Lecture de rapprochement `retrieveRefundState(paymentIntent)` (voir « Rapprochement agrégé » ci-dessous). Un remboursement existant `pending` / `requires_action` est renvoyé avec son statut (pas de second remboursement), jamais comme un succès.
- `PaymentGatewayInterface::refund()` renvoie un `App\Payment\PaymentRefund` (référence + statut). `failed` / `canceled` → `PaymentRefundException` (`refund_failed`, `refund_canceled`).
- Remboursement automatique : `succeeded` → `refunded` + email ; `pending` / `requires_action` → nouvelle issue `refund_processing` (identifiant et statut conservés dans `stripe_processed_events.refund_status`, aucun email) ; `failed` / `canceled` → `refund_failed`, journal `critical` (intervention manuelle).
- Back-office : `succeeded` → transition `refund` ; statut intermédiaire → commande **laissée payée**, `orders.refund_reference` et `orders.refund_status` enregistrés, message à l'administrateur avec le statut (requires_action explicite) ; échec → commande inchangée.
- Réconciliation : `App\Service\Payment\Stripe\StripeRefundReconciler`, appelé par `app:stripe:retry-pending-refunds` (Scheduler, 15 min) après la reprise des `refund_pending`. Relecture chez Stripe hors transaction, puis application sous verrou après revérification : `succeeded` → `refunded` + email (automatique) ou transition `refund` (back-office) ; `failed` / `canceled` → `refund_failed` (automatique) ou commande laissée payée avec le statut d'échec et journal `critical` (back-office, l'administrateur peut relancer). L'événement signé `refund.updated` n'est **pas** traité (la vérification planifiée suffit) ; il reste ignoré par le webhook.
- Limite connue : une relance dans les 24 h d'un remboursement `failed` réutilise la clé d'idempotence `refund-{pi}` et renvoie la réponse mémorisée par Stripe ; la réconciliation suivante la ramène à l'échec. Traitement dans le tableau de bord Stripe.

### STRIPE-TXN-NETWORK-002 (élevée) : aucun appel réseau sous transaction ni verrou

`StripePaymentGateway::initiate()` : (1) transaction courte sous verrou, **sans réseau** (lecture de la session attachée, réutilisation éventuelle) ; (2) création de la session hors transaction ; (3) transaction courte sous verrou, **sans réseau** (attache ou constat d'un gagnant concurrent) ; (4) après le commit, expirations au mieux. Test : `StripePaymentGatewayTest::testAucunAppelReseauNALieuSousTransactionNiVerrou`.

### STRIPE-SESSION-RACE-003 (moyenne) : session faisant autorité

- `orders.stripe_checkout_url` et `orders.stripe_checkout_expires_at` mémorisent la session attachée. Tant qu'elle reste valide au moins 10 min (`StripePaymentGateway::MIN_REUSE_REMAINING_SECONDS`), un nouveau démarrage renvoie **la même URL**, sans appel à Stripe (la langue de la page Checkout reste celle de la commande ; celle des URL de retour, celle du premier démarrage).
- En (3), l'identifiant de session relevé en (1) sert de version : si un démarrage concurrent a attaché entre-temps une session encore valide, elle fait autorité, son URL est renvoyée et la session qu'on vient de créer est expirée. Sinon la nouvelle session est attachée et la précédente (non réutilisable) expirée. Une URL renvoyée à une requête n'est donc jamais expirée par un démarrage concurrent.
- Test : `StripePaymentGatewayTest::testDeuxDemarragesConcurrentsRenvoientDesUrlsEncoreValides`.

### Rapprochement agrégé (décision de l'utilisateur, 2026-12-14)

- À chaque rapprochement, **tous** les remboursements de l'intention de paiement et son `amount_received` sont relus (`StripeApi::retrieveRefundState()`, hors transaction), puis agrégés par `App\Payment\Stripe\StripeRefundAggregator` (fonction pure, aussi utilisée avant de créer un remboursement).
- Finalisation seulement si la somme des seuls `succeeded` couvre `amount_received`. Sinon, s'il reste un remboursement en cours : l'état le plus prudent (`requires_action`, puis `pending`). Sinon : échec (`failed`, ou `canceled` si seuls des remboursements annulés l'expliquent). `failed` et `canceled` ne comptent jamais dans la couverture. En cas d'échec : `refund_failed` et intervention (automatique), ou commande laissée payée et relance possible (back-office).
- Toute mutation se fait ensuite sous verrou pessimiste, après relecture et revérification de l'état attendu. L'email n'est envoyé que par la passe qui fait elle-même passer l'événement à `refunded`.
- La liste des remboursements est lue en entier, page par page (`has_more` / `starting_after`). Un identifiant déjà lu est ignoré. Une page sans nouvel élément ou plus de 100 pages déclenchent une erreur transitoire, plutôt qu'une boucle sans fin ou une liste tronquée.
