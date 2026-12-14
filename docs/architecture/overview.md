# Vue d'ensemble de l'architecture

> Document de référence (étape 12 de `PLAN.md`, internationalisation de l'ADR 0006 ajoutée). Il décrit le code tel qu'il existe ; les choix détaillés sont dans les ADR, le schéma de données dans [`database-schema.md`](database-schema.md), l'environnement Docker dans [`../devops/docker-setup.md`](../devops/docker-setup.md).

## 1. Objet

Plateforme e-commerce **factice** (démonstrateur) de vente de violons et violoncelles (instruments, archets, cordes, étuis, accessoires, entretien) destinée aux passionnés et aux collectionneurs. Les processus externes (paiement, expédition, e-mails) sont simulés. Le site est disponible en français (langue de référence), en anglais, en espagnol et en néerlandais.

## 2. Stack

| Brique | Version / précision | Rôle |
|--------|---------------------|------|
| Symfony | 7.4 LTS (`--webapp`) | Framework, routing, sécurité, formulaires, workflow, mailer |
| PHP | 8.5 (image `php:8.5-fpm`) | `declare(strict_types=1)` dans tous les fichiers ; extension `intl` |
| Doctrine ORM | 3.x (DBAL 4.6) | Persistance, migrations (`doctrine/doctrine-migrations-bundle`) |
| MariaDB | 11.4 | Base relationnelle (mode SQL strict) |
| Twig + AssetMapper | pas de Node.js ni Webpack | Gabarits et assets (`importmap.php`) |
| Symfony UX | `ux-twig-component`, `ux-live-component`, `ux-turbo` | Panier réactif sans JavaScript écrit à la main |
| Symfony Translation | catalogues YAML au format ICU (`translations/`), `twig/intl-extra` | Interface et contenu du catalogue en fr, en, es, nl (ADR 0006) |
| VichUploaderBundle | 3.x | Téléversement des images produit (`product_image`) |
| LiipImagineBundle | driver `gd` | Miniatures (`product_thumb`, `product_large`) |
| EasyAdminBundle | 5 | Back-office `/admin` (français seul) |
| symfony/workflow | `state_machine` | Cycle de vie de la commande (`order_process`) |
| Foundry + DoctrineFixturesBundle | `--dev` | Factories et story de démonstration |
| Messenger + Scheduler | transport `async` (e-mails), transport `stripe_webhooks` (événements Stripe, ADR 0010), transport `scheduler_default` (`App\Scheduler\MainSchedule`, toutes les 15 min) | Consommés par le service `worker` (ADR 0007, section 6.1 ; ADR 0010, section 7.4) |
| Mailpit | conteneur `mailer` | Capture des e-mails en dev |
| Stripe (mode test, optionnel) | `stripe/stripe-php` ^23.1, `symfony/webhook` et `symfony/remote-event` 7.4 | Paiement Stripe Checkout et webhook signé, actifs avec `APP_PAYMENT_GATEWAY=stripe` (ADR 0010, section 7) |

Configuration : `config/packages/*.yaml` (notamment `translation.yaml`, `workflow.yaml`, `security.yaml`, `vich_uploader.yaml`, `rate_limiter.yaml`, `liip_imagine.yaml`) et `config/services.yaml` (paramètres `app.*`, dont `app.locale_requirement`).

## 3. Découpage de `src/`

| Dossier | Contenu | Règle |
|---------|---------|-------|
| `Controller/` | Contrôleurs publics (`HomeController`, `CatalogueController`, `ProductController`, `CartController`, `CheckoutController`, `FakePaymentController`, `AccountController`, `SecurityController`, `RegistrationController`, `ResetPasswordController`) ; `LocaleRootController` (`/`, redirection par langue) | Contrôleurs maigres : délèguent aux services |
| `Controller/Admin/` | `DashboardController` et CRUD EasyAdmin (`Product`, `Category`, `Order`, `User`) ; `OrderTransitionController` (POST des transitions) ; `TranslationTabsErrorMappingTrait` (erreurs rattachées aux onglets de langue) | `#[IsGranted('ROLE_ADMIN')]` sur chaque contrôleur |
| `I18n/` | `Locales` (source unique des langues), `AlternateUrlGenerator` (sélecteur de langue), `CurrentLocale`, `TranslatablePrice` | Langues et URL localisées (section 9) |
| `Catalogue/` | `CategorySlugResolver`, `CategorySlugMatch` (résolution des slugs de catégorie traduits) | Appelé par `CatalogueController::category()` |
| `Log/` | `ResetPasswordTokenProcessor` (processeur Monolog : jeton de réinitialisation masqué dans tous les journaux) et `MaskedException` (copie masquée d'une exception, pour le journal) | Sécurité des journaux (ADR 0008, révision 3) |
| `EventListener/` | `LocaleFromPathListener` (langue du préfixe, pages d'erreur), `LoginTimingListener`, `LogoutRefusedListener`, `RegistrationRateLimitListener`, `PaymentRateLimitListener`, `PasswordResetRateLimitListener`, `AccountRateLimitListener` (modification du compte, ADR 0009), `FakePaymentSwitchListener` | Sécurité, limitation, langue |
| `Twig/Components/` | `CartCounterComponent`, `CartLiveComponent`, `AddToCartButtonComponent` (`#[AsLiveComponent]`) | Pas de `fetch()` manuel (CLAUDE.md §4.2) |
| `Twig/` | Extensions Twig : `NavigationExtension`, `PriceExtension`, `CountryExtension`, `CatalogueTranslationExtension` (`localized_*`, `product_image_alt`), `LocaleSwitchExtension` (`locale_switch_url`, `supported_locales`, `locale_name`) | Formatage et contenu localisés |
| `Service/` | `CartService` (session), `Checkout/` (`OrderPlacer`, `CheckoutSession`, exceptions), `Payment/` (`PaymentProcessor`, `OrderConfirmationMailer`), `Admin/OrderTransitionHandler`, `Admin/CatalogueTranslationSynchronizer`, `UserRegistration`, `PriceFormatter` | Logique métier |
| `Service/Security/` | `PasswordResetRequester` (demande), `PasswordResetter` (réinitialisation), `PasswordResetMailer`, `PasswordChangedMailer`, exceptions `InvalidPasswordResetLinkException` et `PasswordResetThrottledException` | Mot de passe oublié (ADR 0008) |
| `Service/Account/` | `ProfileUpdater` (prénom, nom, e-mail), `PasswordChanger`, `EmailChangedMailer` (avis à l'ancienne adresse), `PasswordAttemptGuard` (échecs du mot de passe actuel), `ProfileChange` (enum : aucun changement, détails, e-mail) | Modification du compte (ADR 0009) |
| `Message/`, `MessageHandler/` | `PasswordResetRequested` (message `async`) et `PasswordResetRequestedHandler` (génère le jeton et envoie l'e-mail de façon synchrone, côté worker) | Traitement asynchrone (ADR 0008, §3) |
| `Routing/` | `PublicUrlGenerator` : URL absolues fondées sur `DEFAULT_URI`, indépendantes de l'en-tête `Host` | Liens des e-mails |
| `Service/Order/` | `OrderPaymentDeadline` (échéance, TTL), `ExpiredOrderCanceller` (annulation par lot), `ExpiredOrdersReport`, `OrderCancellationMailer` (e-mail d'annulation), `OrderEmailContextFactory` (lignes et total formatés, partagés avec la confirmation) | Expiration des commandes (ADR 0007) |
| `Command/` | `CancelExpiredOrdersCommand` (`app:orders:cancel-expired`) : délègue à `ExpiredOrderCanceller` ; `RetryPendingStripeRefundsCommand` (`app:stripe:retry-pending-refunds`) : délègue à `StripePendingRefundRetrier` | Console ; aucune logique |
| `Scheduler/` | `MainSchedule` (`#[AsSchedule('default')]`) : `app:orders:cancel-expired` et `app:stripe:retry-pending-refunds`, toutes les 15 minutes | Planification (ADR 0007, ADR 0010) |
| `Payment/` | `PaymentGatewayInterface`, `PaymentGatewayRegistry`, `PaymentProvider` (`fake`, `stripe`), `FakePaymentGateway`, `PaymentFailureReason`, exceptions de paiement ; `Payment/Stripe/` : `StripePaymentGateway`, `StripeApi` (interface) et `StripePhpApi` (SDK), `StripeCheckoutSessionFactory`, `StripeInstance`, exceptions Stripe | Passerelles isolées des contrôleurs (section 7) |
| `Webhook/` | `StripeRequestParser` (lecture et signature du webhook, `symfony/webhook`) | Entrée HTTP de `/webhook/stripe` (section 7.4) |
| `RemoteEvent/` | `StripeWebhookConsumer` (`#[AsRemoteEventConsumer('stripe')]`, `symfony/remote-event`) | Aiguillage des événements vérifiés, exécuté par le worker |
| `Service/Payment/Stripe/` | `StripeCheckoutCompletedHandler` (décision), `StripeAutomaticRefunder`, `StripePendingRefundRetrier`, `StripeEventRecorder`, `StripeCheckoutCompletedPayload` | Traitement des événements et remboursements Stripe (section 7) |
| `Workflow/` | `OrderStatusMarkingStore`, `OrderGuardSubscriber` (gardes `checkout`, `pay` ; `touch()` à chaque transition), `BlockerMessageFactory` | Machine à états (ADR 0005) |
| `EventSubscriber/` | `OrderPaidSubscriber` (`workflow.order_process.completed.pay`) | Stock, date de paiement |
| `Security/` (hors `Voter/`) | `EmailNormalizer` : forme canonique de l'e-mail (minuscules, sans espaces), source unique de l'inscription, du profil, de la réinitialisation et du back-office | Normalisation (ADR 0009) |
| `Security/Voter/` | `OrderVoter` (`ORDER_VIEW`, `ORDER_PAY`) | Propriété de la commande |
| `Entity/` | `User`, `Category`, `CategoryTranslation`, `Product`, `ProductTranslation`, `ProductImage`, `Order`, `OrderItem`, `ResetPasswordRequest`, `Embeddable/PostalAddress` | Modèle (voir `database-schema.md`) |
| `Enum/` | `OrderStatus` (BackedEnum des états), `ProductSort` (`TranslatableInterface`) | — |
| `Repository/` | Repositories Doctrine | Requêtes complexes hors contrôleurs |
| `Dto/` | `CartLine`, `CatalogueQuery`, `ProductPage`, `RegistrationData`, `ForgotPasswordData`, `ResetPasswordData`, `Checkout/CheckoutData`, `Checkout/AddressData`, `Account/ProfileData`, `Account/PasswordChangeData` | Entrées validées (les formulaires du compte ne sont jamais liés à l'entité `User`, ADR 0009) |
| `Form/` | `CheckoutType`, `PostalAddressType`, `RegistrationFormType`, `ProfileFormType`, `PasswordChangeFormType`, `Admin/ProductImageType`, `Admin/ProductTranslationFormType`, `Admin/CategoryTranslationFormType`, `Admin/Model/` (objets de saisie des onglets) | Formulaires |
| `Service/Admin/` | `OrderTransitionHandler`, `CatalogueTranslationSynchronizer` | Back-office |
| `Validator/` | `CategoryDepth`, `LeafCategory` (contraintes de catégorie), `UniqueLocalizedSlug` (unicité des slugs français et traduits), `StrongPassword` (règles du mot de passe, à l'inscription, à la réinitialisation et au changement), `EmailAvailable` (e-mail libre, hors compte courant), `CurrentPassword` (mot de passe actuel de l'utilisateur connecté), `NotCurrentPassword` (nouveau mot de passe différent de l'actuel) | — |
| `Factory/`, `Story/`, `DataFixtures/` | Données de démonstration (DEV uniquement) | Voir section 11 |

## 4. Modèle de données (résumé)

- Entités : `User`, `Category` (arbre à 2 niveaux, ADR 0001), `Product` (champs « collection » optionnels), `ProductImage` (plusieurs images par produit, ADR 0003), `Order` (avec sa langue), `OrderItem` (snapshot immuable), embeddable `PostalAddress` (adresses copiées dans la commande, ADR 0004), `CategoryTranslation` et `ProductTranslation` (contenu en en, es, nl, ADR 0006).
- Identifiants UUIDv7 ; montants `int` en centimes (aucun `float`) ; images stockées sous forme de nom de fichier (`VARCHAR(255)`).
- Verrou optimiste : `Product.version` (`#[ORM\Version]`, migration `Version20261208104722`).
- Le panier actif n'est **pas** en base : il vit en session.

Détail : [`database-schema.md`](database-schema.md) ; décisions : [ADR 0001 à 0006](decisions/).

## 5. Parcours client

Les URL ci-dessous sont celles du français ; chaque parcours existe dans les autres langues avec son préfixe et ses chemins (section 9).

```mermaid
flowchart LR
    A[Catalogue<br/>/fr/catalogue, /fr/catalogue/slug] --> B[Fiche produit<br/>/fr/produit/uuid]
    B -->|AddToCartButtonComponent| C[Panier Live<br/>/fr/panier, session]
    C -->|connexion exigée| D[Passage en caisse<br/>/fr/commande]
    D -->|OrderPlacer : transaction| E[Commande pending_payment<br/>/fr/commande/uuid]
    E --> F[Paiement factice<br/>/fr/paiement/uuid]
    F -->|Succès : pay| G[Commande paid<br/>stock décrémenté]
    G -->|après commit| H[E-mail de confirmation<br/>Mailpit]
    F -->|Échec : flash, reste payable| F
    F -->|Abandon : cancel| I[Commande cancelled]
```

- Le panier est ouvert aux visiteurs anonymes ; la connexion n'est exigée qu'au moment de commander (décision du 2026-12-03).
- Le compte est obligatoire pour commander (pas de commande invité, Q1).
- `CheckoutController::checkout` compare l'empreinte du panier (`CartService::fingerprint()`) à celle soumise : un panier modifié entre-temps est refusé, et une double soumission renvoie vers la commande déjà créée (`CheckoutSession`).
- La langue du panier n'est jamais enregistrée : changer de langue en cours d'achat ne perd rien. La langue de la commande est celle de la requête de passage en caisse (section 9.6).

### 5.1 Mot de passe oublié (ADR 0008)

Pages publiques, sans préfixe protégé par `access_control` ; réponses en `Cache-Control: no-store`. Chemins par langue (`ResetPasswordController`) :

| Page (nom de route) | fr | en | es | nl |
|---------------------|----|----|----|----|
| Demande (`app_forgot_password_request`) | `/fr/mot-de-passe-oublie` | `/en/forgot-password` | `/es/contrasena-olvidada` | `/nl/wachtwoord-vergeten` |
| E-mail envoyé (`app_forgot_password_check_email`) | `/fr/mot-de-passe-oublie/email-envoye` | `/en/forgot-password/check-email` | `/es/contrasena-olvidada/correo-enviado` | `/nl/wachtwoord-vergeten/email-verzonden` |
| Nouveau mot de passe (`app_reset_password`) | `/fr/reinitialiser-mot-de-passe/{token}` | `/en/reset-password/{token}` | `/es/restablecer-contrasena/{token}` | `/nl/wachtwoord-herstellen/{token}` |

Un utilisateur déjà connecté est renvoyé vers l'accueil. Le lien « Mot de passe oublié ? » figure sur la page de connexion.

1. **Demande** : le POST est limité par IP (`password_reset_ip`, 5 par 15 min). Après validation, `PasswordResetRequester` applique le limiteur par adresse (`password_reset_email`, 3 par heure, clé HMAC de l'adresse normalisée), puis envoie `App\Message\PasswordResetRequested` (adresse, langue). La réponse est **toujours** la même redirection vers la page « e-mail envoyé », que le compte existe ou non.
2. **Worker** : `PasswordResetRequestedHandler` traite le message (transport `async`, `sync` en test). Compte inconnu, ou demande à moins de 15 min de la précédente : rien n'est envoyé (aucune trace visible pour le client). Sinon, un jeton est généré et `PasswordResetMailer` envoie le lien, dans la langue de la demande, **directement par le transport du mailer** (pas de `SendEmailMessage` : le jeton n'est jamais écrit dans `messenger_messages`). Si l'envoi échoue, la demande créée est supprimée puis l'erreur est relancée, et Messenger réessaie le message `PasswordResetRequested` (nouveau jeton à chaque tentative).
3. **Lien** : le GET avec jeton stocke le jeton en session puis redirige (302) vers la même URL sans jeton, avec `Referrer-Policy: no-referrer` : le jeton quitte la barre d'adresse et n'est jamais transmis en `Referer`. Jeton absent, mal formé, expiré, déjà utilisé ou utilisateur supprimé : message unique `security.reset_password.invalid_link`, puis retour à la demande. Le GET est limité par IP (`password_reset_link`, 30 par 15 min).
4. **Nouveau mot de passe** : le POST est limité par IP (`password_reset_submit`, 10 par 15 min). `PasswordResetter` valide le jeton, puis, dans une transaction, consomme la demande par un `DELETE` conditionnel (`ResetPasswordRequestRepository::claim()` : même sélecteur, même compte, non expirée ; verrou de ligne), enregistre le nouveau hash (règles `StrongPassword`, identiques à l'inscription) et supprime **toutes** les demandes du compte. De deux soumissions simultanées du même jeton, une seule aboutit ; l'autre reçoit le message « lien invalide ou expiré ». Après le commit, l'e-mail « mot de passe modifié » part (un échec est journalisé sans annuler la réinitialisation). Aucune connexion automatique : redirection vers la page de connexion. Le changement de hash déconnecte les autres sessions ouvertes sur ce compte.

Autres règles :

- Les administrateurs utilisent le même parcours.
- Une demande en cours est aussi supprimée par `app:user:password <email>` (commande de secours, saisie masquée, minimum 10 caractères) et quand un administrateur change l'e-mail d'un compte dans le back-office (même transaction). Le client supprime aussi ses demandes lorsqu'il change son e-mail ou son mot de passe (section 5.2).
- Les e-mails sont rendus avec la langue de la demande, ne contiennent que des valeurs scalaires, et leurs liens sont absolus, fondés sur `DEFAULT_URI` (`PublicUrlGenerator`).
- Durées : lien valable 1 h ; 15 min minimum entre deux demandes d'un même compte ; demandes expirées purgées après une semaine (`config/packages/reset_password.yaml`).
- En dev, les e-mails n'arrivent dans Mailpit que si le service `worker` tourne (voir [`../devops/docker-setup.md`](../devops/docker-setup.md) §3.1).

### 5.2 Compte client : profil et mot de passe (ADR 0009)

Deux pages en plus de « Mes commandes » (`/fr/compte`), réservées aux utilisateurs connectés (`AccountController`, couvertes par la règle `access_control` `app_account`). Chemins par langue :

| Page (nom de route) | fr | en | es | nl |
|---------------------|----|----|----|----|
| Profil (`app_account_profile`) | `/fr/compte/profil` | `/en/account/profile` | `/es/cuenta/perfil` | `/nl/account/profiel` |
| Mot de passe (`app_account_password`) | `/fr/compte/mot-de-passe` | `/en/account/password` | `/es/cuenta/contrasena` | `/nl/account/wachtwoord` |

- **Profil** : prénom, nom, e-mail et, seulement si l'e-mail change, le mot de passe actuel. **Mot de passe** : mot de passe actuel, nouveau mot de passe (`StrongPassword`, différent de l'actuel, confirmation). Les formulaires portent sur des DTO (`App\Dto\Account\ProfileData`, `PasswordChangeData`), jamais sur l'entité `User` : une soumission invalide ne modifie pas l'entité portée par le jeton de session.
- Le groupe de validation du mot de passe actuel est conditionnel (callback `validation_groups`) : un changement de casse seul n'est pas un changement d'e-mail.
- Réponses : 200 en GET ; 422 si le formulaire soumis est invalide (CSRF compris) ; après succès, redirection (302) vers `/compte` avec un flash. Aucune écriture si rien n'a changé (flash `info`).
- **Services** (logique hors du contrôleur) : `App\Service\Account\ProfileUpdater::update()` renvoie un `ProfileChange` (`None`, `Details`, `Email`) ; `PasswordChanger::change()`. Écriture dans `wrapInTransaction()`. Changement d'e-mail ou de mot de passe : `ResetPasswordRequestRepository::removeRequests()` dans la même transaction (les liens de réinitialisation envoyés à l'ancienne adresse deviennent inutilisables, section 5.1).
- **E-mail normalisé** partout (`App\Security\EmailNormalizer` : minuscules, sans espaces) : inscription, profil, réinitialisation, back-office. Voir [`database-schema.md`](database-schema.md) §3.1.
- **Contraintes** : `App\Validator\EmailAvailable` (exclut le compte courant ; `UniqueEntity` n'est pas utilisé sur le DTO), `CurrentPassword` (vérifie le mot de passe de l'utilisateur connecté ; chaque échec est compté par `PasswordAttemptGuard`), `NotCurrentPassword` (`validation.password_same_as_current`).
- **Course à l'écriture** : une violation d'unicité au moment de l'écriture devient `EmailAlreadyUsedException`, affichée sur le champ e-mail (422). L'entité est restaurée et l'EntityManager réinitialisé avant le rendu de la page.
- **Avis à l'ancienne adresse** (`App\Service\Account\EmailChangedMailer`, après le commit) : langue de la requête (`CurrentLocale`), gabarit `email/email_changed.html.twig`, sans lien d'action et sans la nouvelle adresse. `app.support_email` (`config/services.yaml`, adresse fictive `support@instruments.test`, à définir pour la préproduction) sert de contact et de `Reply-To`. Aucun e-mail n'est envoyé à la nouvelle adresse.
- **Mot de passe modifié** : `PasswordChangedMailer` (ADR 0008), après le commit. Une erreur d'envoi est journalisée et n'annule pas la modification (idem pour l'avis d'e-mail).
- **Sessions** : après un changement d'e-mail ou de mot de passe réussi, `Request::getSession()->migrate(true)` ; l'utilisateur reste connecté dans sa session. Les autres sessions du compte sont déconnectées à leur requête suivante : `User::__serialize()` ne met dans la session que l'empreinte crc32c du hash, et le pare-feu compare identifiant et hash à chaque requête (`ContextListener::hasUserChanged()`). Changement de prénom ou de nom seul : ni migration ni déconnexion.
- **Limiteurs** (`AccountRateLimitListener`, `kernel.request`, priorité 7, après le pare-feu) :
  - `account_update` (`config/packages/rate_limiter.yaml`, `sliding_window`) : 5 POST par 15 min, clé par page et par utilisateur (`profile:<uuid>`, `password:<uuid>`). Toutes les soumissions comptent, valides ou non. Le GET n'est pas limité.
  - `account_password_failures` (`fixed_window`) : 20 échecs du mot de passe actuel par 24 h et par utilisateur, compteur partagé par les deux pages. Épuisé, les POST sont refusés sans vérifier le mot de passe.
  - Refus : 429 avec `rate_limit/too_many_requests.html.twig` et `Retry-After`, sans effet de bord.
- **Journaux** : `info` avec l'UUID de l'utilisateur seulement ; jamais l'ancienne ni la nouvelle adresse, jamais de mot de passe.
- **Commandes** : les e-mails de commande (confirmation, annulation, annulation automatique) partent vers l'e-mail **courant** du client ; `Order` ne conserve aucun instantané de l'adresse.
- **Hors périmètre** : langue préférée, suppression du compte client, thème de formulaire accessible global (les deux gabarits du compte portent `aria-invalid` et `aria-describedby`, ADR 0009 §11).

## 6. Workflow `order_process`

Configuration : `config/packages/workflow.yaml` (`state_machine`, `supports: App\Entity\Order`, `initial_marking: cart`, `audit_trail` activé). Le marking store est `App\Workflow\OrderStatusMarkingStore` : il écrit la propriété privée `Order::$status` ; aucun `setStatus()` public n'existe.

```mermaid
stateDiagram-v2
    [*] --> cart : construction (transitoire, jamais persistée)
    cart --> pending_payment : checkout
    pending_payment --> paid : pay
    pending_payment --> cancelled : cancel
    cart --> cancelled : cancel
    paid --> shipped : ship
    paid --> refunded : refund
    shipped --> refunded : refund
    shipped --> [*]
    cancelled --> [*]
    refunded --> [*]
```

| Transition | De → vers | Garde (`OrderGuardSubscriber`) | Effets |
|------------|-----------|--------------------------------|--------|
| `checkout` | `cart` → `pending_payment` | ≥ 1 ligne ; total > 0 ; total ≤ 20 000 000 € (`MAX_ORDER_TOTAL_IN_CENTS`) | Commande flushée en `pending_payment` par `OrderPlacer` |
| `pay` | `pending_payment` → `paid` | Délai non dépassé (`OrderPaymentDeadline`) ; chaque produit existe, est publié, stock ≥ quantité | `OrderPaidSubscriber` : décrément du stock, `paidAt` ; e-mail après commit. Déclenchée par le paiement factice (`PaymentProcessor`) ou par le webhook Stripe (`PaymentApplier`, section 7) |
| `cancel` | `cart`, `pending_payment` → `cancelled` | — | « Abandon » du paiement factice (`PaymentProcessor`, sans e-mail) ; annulation automatique par `ExpiredOrderCanceller` (avec e-mail, section 6.1) ; back-office (sans e-mail) |
| `ship` | `paid` → `shipped` | — | Back-office uniquement |
| `refund` | `paid`, `shipped` → `refunded` | — | Back-office, remboursement par la passerelle qui a encaissé (section 7.5) ; le stock **n'est pas** remis en vente automatiquement. Le webhook Stripe déclenche aussi un remboursement automatique (`refund_pending`), sans passer par cette transition |

Points notables :
- Pas de transition `fail` : un paiement refusé laisse la commande en `pending_payment`.
- Pas de réservation de stock au passage en caisse ; le stock est contrôlé par la garde `pay` puis décrémenté sous verrou.
- Tout passage dans une place met à jour `updatedAt` (listener `workflow.order_process.entered`).
- Les messages des gardes sont des clés de traduction, traduites à l'affichage (section 9.5).
- Le contrôle du graphe : `docker compose exec php php bin/console workflow:dump order_process`.

### 6.1 Annulation automatique des commandes expirées (ADR 0007)

- **Échéance** : `App\Service\Order\OrderPaymentDeadline` calcule `createdAt + app.order_payment_ttl` (variable `ORDER_PAYMENT_TTL`, ISO 8601, défaut `PT24H`). `createdAt` est l'instant d'entrée en `pending_payment` (la place `cart` n'est jamais persistée) ; aucune colonne ajoutée. Comparaisons en PHP avec l'horloge injectée, jamais `NOW()` en SQL. Borne incluse. Un TTL invalide fait échouer le service (erreur explicite).
- **Garde `pay`** (`OrderGuardSubscriber::guardPay()`, blocage `order_payment_expired`) : une commande expirée ne peut plus être payée, même si la tâche planifiée n'est pas encore passée. `PaymentProcessor` renvoie alors `expired: true` (un seul message, `FakePaymentController` redirige vers la commande avec un message flash). `OrderVoter::ORDER_PAY` refuse aussi, pour masquer le bouton « Payer ».
- **Page de commande** : `CheckoutController` transmet l'échéance (« à payer avant le … ») ; si elle est dépassée, un message « délai dépassé » remplace le bouton de paiement.
- **Annulation** : `App\Service\Order\ExpiredOrderCanceller` sélectionne les identifiants (`OrderRepository::findExpiredPendingPaymentIds()`, limite 200 par passage), puis, **une transaction par commande** : verrou pessimiste sur la commande, revérification (encore `pending_payment` et délai passé), transition `cancel` via le workflow (`apply`, jamais `setStatus()`), commit. L'e-mail part après le commit (`OrderCancellationMailer::sendExpired()`, asynchrone, langue `orders.locale`, gabarit `templates/email/order_cancelled_expired.html.twig`). Une erreur technique arrête le lot ; le passage suivant reprend.
- **Planification** : `App\Scheduler\MainSchedule` lance `RunCommandMessage('app:orders:cancel-expired')` toutes les 15 minutes, transport `scheduler_default`, consommé par le service `worker` (dev et préproduction). Pas de `stateful()` ni de `lock()` : le traitement est idempotent, un seul worker tourne.
- **Commande console** : `app:orders:cancel-expired [--dry-run] [--limit=N]` (`App\Command\CancelExpiredOrdersCommand`), même traitement en manuel et en planifié.
- **Périmètre** : seule l'annulation automatique envoie un e-mail d'annulation. Pas de remise en stock (pas de réservation) ; les images archivées dans l'instantané sont conservées.
- Exploitation : [`../devops/docker-setup.md`](../devops/docker-setup.md) §3.1 (dev), [`../devops/vps-preprod.md`](../devops/vps-preprod.md) §8.1 (préproduction).

## 7. Paiement

### 7.1 Passerelles (ADR 0010)

- **Choix** : `APP_PAYMENT_GATEWAY` (`fake` par défaut, ou `stripe` : Stripe en mode test) est lu par l'enum `App\Payment\PaymentProvider`. Une valeur inconnue fait échouer la résolution du service (`enum:` dans `config/services.yaml`).
- **Interface** : `App\Payment\PaymentGatewayInterface` : `provider()`, `initiate(Order): string` (URL de redirection, n'applique jamais `pay`), `refund(Order): string` (référence du remboursement), `abandon(Order): void` (rend la tentative caduque, au mieux). La confirmation n'en fait **pas** partie : avec Stripe, elle vient exclusivement du webhook signé.
- **Registre** : `App\Payment\PaymentGatewayRegistry`, locator des services taggés `app.payment_gateway` (construction paresseuse). `active()` sert aux nouveaux paiements ; `for($provider)` sert au remboursement, c'est-à-dire la passerelle qui a **encaissé** la commande (`orders.payment_provider`), même si la passerelle active a changé depuis.
- **Disponibilité** : `App\Service\Payment\PaymentAvailability` (exposée à Twig, `payment_available`) : vrai avec Stripe, et avec la passerelle factice si `APP_FAKE_PAYMENT_ENABLED=1`.
- **Démarrage** : `POST /{langue}/commande/{id}/paiement` (`app_order_pay`, jeton CSRF) appelle `App\Service\Payment\PaymentInitiator::start()` : 404 si le paiement est désactivé ; refus avec messages de garde si `pay` est bloquée ; sinon `initiate()` de la passerelle active. Motifs d'indisponibilité en liste blanche (`App\Payment\PaymentFailureReason`, clés de traduction) : aucun texte venant d'une passerelle n'atteint le traducteur (audit B2).
- **Application d'un paiement** : `App\Service\Payment\PaymentApplier`, commun au paiement factice (`PaymentProcessor`) et au webhook Stripe : verrou pessimiste sur la commande puis sur ses produits, garde `pay`, `Order::recordPayment()` (fournisseur, référence, session Stripe), transition `pay`. Le montant n'est jamais fourni par le client.
- **Plafond** : 20 M€ par commande (garde `checkout`) ; un paiement Stripe est en plus limité à 999 999,99 € (`StripeCheckoutSessionFactory::MAX_AMOUNT_IN_CENTS`).

### 7.2 Paiement factice

- `FakePaymentGateway` (implémente l'interface) : trois issues `succes`, `echec`, `abandon` (valeurs techniques, non traduites), portées par la méthode propre `confirm(Order, string $issue)` ; la référence de paiement (`FAKE-…`) est générée côté serveur.
- `FakePaymentController` : `GET /{langue}/paiement/{id}` (page imitant une passerelle, chemin `/payment/`, `/pago/`, `/betaling/` selon la langue) ; `POST` sur `…/{issue}` protégé par un jeton CSRF propre à (commande, issue). `OrderVoter::PAY` exige une commande en `pending_payment` appartenant à l'utilisateur connecté ; sinon, redirection vers la commande avec un message flash. `ORDER_VIEW` refuse en 404 à tout autre que le propriétaire ou un administrateur.
- `PaymentProcessor::process()` :
  - **succès** : transaction ; verrou pessimiste (`PESSIMISTIC_WRITE`) sur la commande puis sur ses produits (ordre d'UUID croissant, contre les interblocages) ; relecture du statut (idempotence) ; `can('pay')` ; `setPaymentReference()` ; `apply('pay')`. En cas d'exception, la file d'e-mails est réinitialisée ;
  - **après commit uniquement** : `OrderConfirmationMailer::sendPending()` envoie l'e-mail de confirmation (visible dans Mailpit) ;
  - **abandon** : transition `cancel` (sous verrou) ;
  - **échec** : aucun changement d'état, message flash.
- Le montant n'est jamais fourni par le client : il est lu dans la commande.
- Une commande dont le délai de paiement est dépassé est refusée (garde `pay`, section 6.1) : « Abandon » n'est plus proposé pour elle, c'est la tâche planifiée qui l'annule.

### 7.3 Stripe Checkout (mode test)

Activé par `APP_PAYMENT_GATEWAY=stripe`, avec `STRIPE_SECRET_KEY` (`sk_test_…`) et `STRIPE_WEBHOOK_SECRET` (`whsec_…`). Le SDK `stripe/stripe-php` (^23.1) est encapsulé derrière l'interface `App\Payment\Stripe\StripeApi` (implémentation `StripePhpApi`, version d'API épinglée dans `StripePhpApi::API_VERSION`) ; les tests utilisent une implémentation en mémoire, sans appel réseau.

- **Clés** : une clé `sk_live_` ou `rk_live_` est refusée, ainsi qu'une valeur vide ou contenant `FAUX` (`StripeConfigurationException`, vérifiée au premier appel réseau).
- **Durée** : avec Stripe, `ORDER_PAYMENT_TTL` doit valoir au moins `PT1H` (sinon le démarrage du paiement échoue explicitement).
- **Session** (`StripeCheckoutSessionFactory`, `StripePaymentGateway::initiate()`) : mode `payment`, carte seule, `eur`, une ligne par article (nom et prix unitaire figés, quantité) ; `expires_at` = min(échéance de la commande − 15 min, maintenant + 24 h), au moins 31 min devant (sinon refus `too_late`) ; `client_reference_id` et métadonnée `order_id` = UUID de la commande ; métadonnée `app_instance` (sur la session et l'intention de paiement) ; langue de Checkout = langue de la requête ; e-mail du client pré-rempli ; retour sur la commande (`app_order_show`) avec `payment=return` ou `payment=cancelled`. L'URL renvoyée doit commencer par `https://checkout.stripe.com/`, sinon refus.
- **Concurrence** : la session précédente de la commande est lue et expirée au mieux sous verrou ; la nouvelle est rattachée sous verrou (`stripe_checkout_session_id`, unique). Si la commande n'est plus `pending_payment` à ce moment, la session est expirée et le client reçoit le message « Cette commande n'est plus en attente de paiement ».
- **Erreur de l'API** : message générique (`provider_unavailable`) ; le code d'erreur Stripe seul est journalisé.
- **Abandon** : la transition `cancel` du back-office expire, après le commit et au mieux, la session Checkout ouverte de la commande (quelle que soit la passerelle active). Sans e-mail.

### 7.4 Webhook `/webhook/stripe`

- **Configuration** : `config/packages/webhook.yaml` (`framework.webhook.routing.stripe` : parseur `App\Webhook\StripeRequestParser`, secret `STRIPE_WEBHOOK_SECRET`) ; `config/routes/webhook.yaml` (préfixe `/webhook`). Pare-feu `webhook` (`^/webhook/`, `security: false`) : aucune session, l'authenticité vient de la signature. Caddy (préproduction) n'applique pas la protection HTTP Basic à ce chemin.
- **Réception** (`StripeRequestParser`) : POST, en-tête `Stripe-Signature`, JSON ; corps de 256 Kio au plus (413 au-delà, contrôle aussi fait par nginx, `docker/nginx/`). Requête non conforme, secret absent ou factice, ou signature invalide (tolérance de 300 s, vérifiée par le SDK sans réseau) : **406** avec un message neutre. La charge utile du `RemoteEvent` est réduite aux champs utiles (identifiants, montant, devise, métadonnées, état de paiement) : jamais d'e-mail, d'adresse ni de JSON brut, car elle est sérialisée dans `messenger_messages`.
- **File** : `Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage` → transport `stripe_webhooks` (`config/packages/messenger.yaml`) : 6 réessais espacés (1, 3, 9, 27, 81, 243 min), puis transport `failed`. La réponse HTTP part dès que l'événement est en file ; le worker le traite. En test, la file est `sync`.
- **Aiguillage** (`App\RemoteEvent\StripeWebhookConsumer`, `#[AsRemoteEventConsumer('stripe')]`) : `checkout.session.completed` → `StripeCheckoutCompletedHandler` ; tout autre type (dont `checkout.session.expired`) → enregistré `ignored`, sans effet sur la commande.
- **Traitement de `checkout.session.completed`** (`StripeCheckoutCompletedHandler`, idempotent par `event_id`, table `stripe_processed_events`, section 3.11 du schéma) :
  1. contrôles sans base : mode production, sans `order_id`, autre instance (`app_instance` ≠ `StripeInstance::id()`), session non payée ou incomplète → `ignored` ;
  2. commande « de confiance » = UUID valide **et** `client_reference_id` égal à la métadonnée ; sinon → `manual_review` (aucun remboursement automatique) ;
  3. transaction : verrou sur la commande et ses produits, puis : commande absente → `manual_review` ; montant ou devise différents → `refund_pending` ; même paiement déjà appliqué → `ignored` ; sinon `PaymentApplier` : appliqué → `applied` ; commande annulée ou déjà payée → `refund_pending` (`order_cancelled` / `already_paid`) ; délai dépassé → `refund_pending` (`expired`) ; stock insuffisant → `refund_pending` (`out_of_stock`) ;
  4. **après commit seulement** : `applied` → e-mail de confirmation et expiration de l'éventuelle ancienne session ; `refund_pending` → remboursement automatique (ci-dessous).
- **Pas de confiance dans la redirection** : le retour du client sur Checkout n'applique rien ; seul le webhook confirme le paiement.

### 7.5 Remboursements

- **Automatique** (`StripeAutomaticRefunder`, hors transaction) : `refundPaymentIntent()` avec la clé d'idempotence `refund-{payment_intent}`. Un remboursement déjà présent et couvrant le montant encaissé vaut succès (jamais de doublon). Succès → `refunded` et e-mail « paiement remboursé » (sauf commande inconnue). Panne transitoire → `RuntimeException`, Messenger réessaie. Refus définitif → `refund_failed` et traitement manuel dans le tableau de bord Stripe. Clé absente ou invalide → réessai possible après correction.
- **Reprise planifiée** (`App\Service\Payment\Stripe\StripePendingRefundRetrier`, `app:stripe:retry-pending-refunds`, `MainSchedule` toutes les 15 min) : reprend les `refund_pending` âgés de 30 min au moins, 50 au plus par passage ; chaque événement est réservé par une mise à jour conditionnelle avant reprise.
- **Manuel** (`OrderTransitionHandler`, transition `refund` du back-office) : la passerelle qui a encaissé la commande rembourse (`PaymentGatewayInterface::refund()`), puis `Order::recordRefund()` et la transition `refund`. Si Stripe refuse, la commande reste inchangée. Si le remboursement a réussi mais que son enregistrement échoue, un message demande de vérifier le tableau de bord (aucune perte silencieuse).
- **Revue manuelle** : `manual_review` n'est jamais remboursé automatiquement ; il est traité dans le tableau de bord Stripe de test.

### 7.6 Journaux et secrets

- Journaux : identifiants Stripe, UUID de commande et codes d'erreur courts seulement. Ni corps de webhook, ni en-tête de signature, ni secret, ni exception du SDK (qui contient le corps HTTP) ne sont journalisés ou relancés.
- Exploitation : [`../devops/docker-setup.md`](../devops/docker-setup.md) §3.2 (dev, relais `stripe-cli`), [`../devops/vps-preprod.md`](../devops/vps-preprod.md) §8.2 (préproduction).
- Décision et alternatives : [ADR 0010](decisions/0010-paiement-stripe-mode-test.md).

## 8. Back-office (`/admin`)

- Le back-office est **en français seul** et reste sur `/admin`, sans préfixe de langue.
- `DashboardController` : `#[AdminDashboard(routePath: '/admin')]` et `#[IsGranted('ROLE_ADMIN')]`, plus `access_control ^/admin → ROLE_ADMIN`. La page d'accueil redirige vers la liste des commandes.
- **Produits** (`ProductCrudController`) : CRUD complet, images via `ProductImageType` (Vich). Onglets : « Fiche (français) » (champs de base), puis « Anglais », « Espagnol », « Néerlandais » (section 9.10). Verrou optimiste : un champ caché `version` (non mappé) est comparé à `Product.version` à la soumission ; un écart refuse l'enregistrement avec un message d'obsolescence.
- **Catégories** (`CategoryCrudController`) : onglets « Français (référence) » puis les trois langues. Suppression affichée seulement si la catégorie est vide (ni enfants ni produits).
- **Utilisateurs** : création désactivée ; suppression affichée seulement si le compte n'a aucune commande (Q7 ; `RESTRICT` en base).
- **Commandes** (`OrderCrudController`) : lecture seule (création, édition, suppression et suppression par lot désactivées), avec la langue de la commande affichée. Les transitions `ship`, `refund`, `cancel` passent par `OrderTransitionController` : POST, jeton CSRF propre à (commande, transition), puis `OrderTransitionHandler`, qui relit la commande sous verrou et applique la transition via le workflow. `pay` et `checkout` ne sont pas accessibles depuis le back-office.

## 9. Internationalisation (ADR 0006)

### 9.1 Langues

- `App\I18n\Locales` est la **source unique** : `DEFAULT = 'fr'`, `SUPPORTED = ['fr', 'en', 'es', 'nl']`, `TRANSLATED = ['en', 'es', 'nl']`, libellés français du back-office (`BACK_OFFICE_LABELS`), `normalize()` (repli sur `fr`).
- Configuration cohérente avec la classe : `framework.enabled_locales` et `default_locale: fr` (`config/packages/translation.yaml`), `translator.fallbacks: [fr]`, paramètre `app.locale_requirement: 'fr|en|es|nl'` (`config/services.yaml`, pour la route Live).
- Le français est la langue de référence : il reste dans les colonnes des entités (`Product`, `Category`) ; les langues étrangères sont dans des tables de traduction (9.7).

### 9.2 Routage : préfixe et chemins par langue

`config/routes.yaml` importe trois ensembles :

| Import | Contenu | Préfixe |
|--------|---------|---------|
| `controllers_public` | `src/Controller/` (sans `Admin/` ni `LocaleRootController`) | `/fr`, `/en`, `/es`, `/nl` |
| `controllers_admin` | `src/Controller/Admin/` | aucun (`/admin`, en français) |
| `controller_root` | `LocaleRootController` | aucun (`/`) |

- Chaque `#[Route]` public déclare ses chemins par langue : `#[Route(path: ['fr' => '/panier', 'en' => '/cart', 'es' => '/carrito', 'nl' => '/winkelwagen'], name: 'app_cart', methods: ['GET'])]`. La route de l'accueil n'a pas de chemin propre : elle reçoit uniquement le préfixe.
- Symfony crée une route par langue (`app_cart.fr`, `app_cart.en`…) ; à l'exécution, `_route` vaut le **nom canonique** `app_cart`, et `_locale` est fixé par la route. Conséquences : les écouteurs (`_route`), `form_login`/`logout` et `redirectToRoute('app_cart')` ne changent pas ; la langue vient du contexte.
- `debug:router` affiche les noms suffixés. Table des chemins (extrait ; la liste complète est dans l'ADR 0006 § 2) :

| Route canonique | fr | en | es | nl |
|-----------------|----|----|----|----|
| `app_home` | `/fr` | `/en` | `/es` | `/nl` |
| `app_catalogue` | `/fr/catalogue` | `/en/catalogue` | `/es/catalogo` | `/nl/catalogus` |
| `app_product_show` | `/fr/produit/{id}` | `/en/product/{id}` | `/es/producto/{id}` | `/nl/product/{id}` |
| `app_cart` | `/fr/panier` | `/en/cart` | `/es/carrito` | `/nl/winkelwagen` |
| `app_checkout` | `/fr/commande` | `/en/checkout` | `/es/pedido` | `/nl/bestellen` |
| `app_login` | `/fr/connexion` | `/en/login` | `/es/iniciar-sesion` | `/nl/inloggen` |
| `app_register` | `/fr/inscription` | `/en/register` | `/es/registro` | `/nl/registreren` |
| `app_account` | `/fr/compte` | `/en/account` | `/es/cuenta` | `/nl/account` |

- Les paramètres de requête (`sort`, `page`, `rare`) et les valeurs de `{issue}` ne sont pas traduits.
- **Racine `/`** : `LocaleRootController` répond **302** vers l'accueil de la langue préférée du navigateur (`Request::getPreferredLanguage()`, `fr` par défaut), avec `Vary: Accept-Language`.
- **Anciennes URL sans préfixe** (`/catalogue`, `/panier`…) : **404**, sans redirection.
- **Pages d'erreur** : `LocaleFromPathListener` applique la langue du premier segment du chemin avant le routeur ; une 404 sur `/en/…` s'affiche en anglais.
- **Composants Live** : une seule route `/{_locale}/_components/…` (chemin technique non traduit) ; l'URL est générée dans la langue de la page.

### 9.3 Sécurité par route

- `security.yaml` : `^/admin` → `ROLE_ADMIN` (par chemin, inchangé) ; les pages protégées (compte, commande, paiement) → `ROLE_USER` par **nom de route** : `route: '^app_(account|checkout|order_|fake_payment)'`, valable dans toutes les langues.
- `form_login` (`app_login`), `logout` (`app_logout`) et `default_target_path` (`app_home`) désignent les noms canoniques.
- Les `#[IsGranted]` des contrôleurs restent la seconde barrière.

### 9.4 Sélecteur de langue et `hreflang`

- Fonction Twig `locale_switch_url(locale, withQuery)` : `App\I18n\AlternateUrlGenerator` reprend la route et les paramètres de la page courante, dans la langue cible. Les filtres du catalogue (`sort`, `page`, `rare`) sont conservés. Pour une route POST, une page d'erreur ou une route absente dans la langue cible : accueil de cette langue.
- Le contrôleur peut fournir des paramètres propres à chaque langue via l'attribut `_alternate_route_params` (utilisé pour le slug de catégorie).
- `base.html.twig` : `<html lang="{{ app.request.locale }}">`, un `<link rel="alternate" hreflang>` par langue (mêmes pages) et `x-default` vers `/`, et quatre liens dans l'en-tête (nom de la langue dans sa propre langue, `aria-current` sur la langue active). Sans JavaScript.
- Le panier (session) et l'empreinte de commande ne dépendent pas de la langue.

### 9.5 Traduction de l'interface

- **Fichiers** : `translations/messages+intl-icu.{fr,en,es,nl}.yaml` et `translations/validators+intl-icu.{fr,en,es,nl}.yaml`. Format ICU (pluriels, paramètres nommés `{name}`). Clés abstraites en `snake_case`, par écran ou fonction : `common.*`, `nav.*`, `home.*`, `catalogue.*`, `product.*`, `cart.*`, `checkout.*`, `order.*`, `payment.*`, `account.*`, `security.*`, `registration.*`, `form.*`, `email.*`, `error.*`, `rate_limit.*`.
- **Domaines** : `messages` (interface publique), `validators` (contraintes et messages de formulaire publics).
- **Back-office** : `translations/admin/validators+intl-icu.fr.yaml`, **français seul** (clés `validation.admin.*`, domaine `validators`). Il est exclu du test de parité ; les langues étrangères n'ont donc pas ces clés, et `debug:translation --only-missing` les signale comme manquantes.
- **Messages produits par le code** : les services et exceptions destinés au client portent des clés (`TranslatableMessage`) ; `OrderGuardSubscriber` crée ses `TransitionBlocker` avec une clé et des paramètres ; `OrderStatus`, `ProductSort` et `TranslatablePrice` sont `TranslatableInterface`. Les contrôleurs traduisent au moment de l'ajout des messages flash.
- **Tests** : `tests/I18n/TranslationParityTest` vérifie que `en`, `es` et `nl` ont exactement les clés de `fr` (`messages` et `validators`). `tests/I18n/LocalesTest` vérifie la concordance entre `Locales`, `enabled_locales`, `app.locale_requirement` et `config/routes.yaml`.

### 9.6 Commande : langue enregistrée

- `Order::$locale` (`VARCHAR(5)`, défaut `fr`) est fixée au constructeur, sans setter. `CheckoutController` transmet `$request->getLocale()` à `OrderPlacer::place()`.
- `OrderItem::snapshotOf()` archive le nom du produit dans la langue de la commande (`Product::getLocalizedName()`) ; « Ma commande » et l'e-mail affichent ce nom tel qu'archivé.
- **E-mail de confirmation** : `TemplatedEmail::locale()` prend la langue de la commande ; sujet, expéditeur, montants (`PriceFormatter`) et attribut `lang` du gabarit sont dans cette langue.

### 9.7 Contenu du catalogue

- Les colonnes françaises restent sur `Product` (`name`, `description`, `provenance`) et `Category` (`name`, `slug`, `description`). Les traductions sont dans `ProductTranslation` et `CategoryTranslation`, pour `en`, `es`, `nl` seulement (schéma : [`database-schema.md`](database-schema.md) §3.8 et §3.9).
- **Une traduction est complète ou absente** : nom et description pour un produit ; nom et slug pour une catégorie. Repli sur le français : `getLocalizedName($locale)`, `getLocalizedDescription()`, `getLocalizedProvenance()`, `getLocalizedSlug()`.
- Filtres Twig (`CatalogueTranslationExtension`), dans la langue de `LocaleSwitcher` (page, requête Live ou e-mail) : `localized_name`, `localized_description`, `localized_provenance`, `localized_slug`. Fonction `product_image_alt()` : texte alternatif en français si saisi, sinon construit à partir du nom traduit (clé `product.image_alt`).
- Les collections de traductions sont chargées en `fetch: EAGER` (chargement par lots de Doctrine), ce qui évite en principe une requête par fiche dans les listes et le menu ; ne jamais filtrer ces collections par jointure (elles seraient considérées comme complètes).
- **Produits** : pas de slug (URL `/{langue}/produit/{uuid}`). `makerName`, `yearMade` et `altText` ne sont pas traduits.

### 9.8 Slugs de catégorie traduits

- `App\Catalogue\CategorySlugResolver::resolve($slug, $locale)` :
  1. slug traduit dans la langue de la page → page affichée (URL canonique) ;
  2. slug français, la catégorie a une traduction dans cette langue → **301** vers le slug traduit (seuls les paramètres du catalogue validés par `CatalogueQuery` sont conservés : `sort`, `rare`, `page`) ;
  3. slug français, pas de traduction → page affichée (repli) ;
  4. sinon → **404** (un slug d'une autre langue ne redirige pas).
- Unicité : `category_translation` a des index uniques `(category_id, locale)` et `(locale, slug)` ; `App\Validator\UniqueLocalizedSlug` (contrainte de classe sur `Category`) refuse qu'un slug traduit reprenne le slug français d'une autre catégorie, et inversement.

### 9.9 Prix

- `App\Service\PriceFormatter::format(int $cents, ?string $locale)` : formatage par table (séparateurs, position du symbole ; l'euro partout). Exemples : fr `4 850 000,00 €`, en `€4,850,000.00`, es `4.850.000,00 €`, nl `€ 4.850.000,00`.
- Les montants restent des `int` en centimes ; le plafond de commande est formaté à l'affichage, jamais écrit en dur dans un message.

### 9.10 Back-office à onglets par langue

- Produit : onglet « Fiche (français) », puis « Anglais », « Espagnol », « Néerlandais » ; catégorie : « Français (référence) », puis les trois mêmes onglets. Les onglets sont toujours présents.
- Chaque onglet de langue est un champ **non mappé** dont l'objet de saisie est `App\Form\Admin\Model\ProductTranslationInput` ou `CategoryTranslationInput` (mutable, distinct du DTO de requête).
- **Tout ou rien** : onglet entièrement vide → traduction retirée ; complet → créée ou mise à jour ; partiel → erreur sur l'onglet, rien n'est appliqué.
- `CatalogueTranslationSynchronizer` applique les onglets sur `POST_SUBMIT`, avant la validation de l'entité. Tout changement appelle `Product::touch()`, pour que le verrou optimiste `version` vérifie aussi une modification qui ne touche que les traductions.
- **Erreurs** : `TranslationTabsErrorMappingTrait` rattache les violations `translations[<langue>].<champ>` au champ de l'onglet correspondant. Le haut du formulaire ne reçoit que les erreurs globales.
- Colonne « Traductions » dans les listes (ex. `EN ES —`), pour repérer les fiches incomplètes.

## 10. Sécurité (résumé des mesures en place)

| Domaine | Mesure | Où |
|---------|--------|----|
| Rôles | `ROLE_USER`, `ROLE_ADMIN` (hiérarchie : admin ⊃ user) | `security.yaml` |
| Contrôle d'accès | `access_control` sur `/admin` (chemin) et sur les pages protégées (nom de route, toutes langues) ; `#[IsGranted]` sur les contrôleurs admin ; `OrderVoter` | `security.yaml`, contrôleurs |
| Mots de passe | Hachage `auto` ; ≥ 10 caractères, `PasswordStrength` (MEDIUM), `NotCompromisedPassword` | `security.yaml`, `RegistrationData` |
| Énumération | `LoginTimingListener` (temps de réponse égalisé) ; `UniqueEntity` conservé à l'inscription (risque accepté, pas de vérification d'e-mail) | `EventListener/` |
| Anti force brute | `login_throttling` : 5 échecs par minute et par IP + identifiant | `security.yaml` |
| Limitation | Inscription : 5 par heure et par IP (`sliding_window`) ; paiement factice et `POST /commande` (10 par minute) ; mot de passe oublié (4 limiteurs, section 5.1) ; modification du compte (`account_update` : 5 POST par 15 min et par page ; `account_password_failures` : 20 échecs du mot de passe actuel par 24 h, section 5.2) | `rate_limiter.yaml`, `EventListener/` |
| Modification du compte | Mot de passe actuel exigé pour changer l'e-mail ou le mot de passe ; nouveau mot de passe différent de l'actuel ; avis à l'ancienne adresse ; autres sessions déconnectées après changement d'e-mail ou de mot de passe ; empreinte (crc32c) du hash dans la session ; CSRF sur les deux formulaires | `AccountController`, `Service/Account/`, `User::__serialize()` |
| Mot de passe oublié | Jeton aléatoire ; en base, seuls le sélecteur et l'empreinte HMAC ; valable 1 h ; demandes supprimées après usage ; réponse identique pour toutes les adresses ; jeton hors de la barre d'adresse et des journaux (`***` dans nginx, Caddy et Monolog : `route_parameters.token`, `request_uri`, messages et exceptions) | `ResetPasswordController`, `PasswordResetter`, `App\Log\ResetPasswordTokenProcessor`, `docker/nginx/`, `docker/caddy/Caddyfile` |
| CSRF | Connexion, déconnexion (`LogoutRefusedListener` pour le refus), formulaires Symfony, paiement factice et transitions admin (jetons par action) | contrôleurs, `security.yaml` |
| Identifiants | UUID dans les URL publiques (`Requirement::UUID_V7` sur les commandes et le paiement) | routes |
| Uploads | `Assert\Image` : 2 Mo max, JPEG/PNG/WebP ; nom régénéré (`SmartUniqueNamer`) ; fichiers dans `public/uploads/products/` servis par nginx | `ProductImage`, `vich_uploader.yaml` |
| Intégrité | Montants en `int` ; `OrderItem` immuable ; verrous pessimistes au paiement ; verrou optimiste sur `Product` | entités, `PaymentProcessor` |
| En-têtes HTTP | `X-Frame-Options`, `nosniff`, `Referrer-Policy` (`no-referrer` posé par Symfony sur la redirection qui retire le jeton de réinitialisation, sinon celle de nginx), `Permissions-Policy`, CSP (appliquée, sans `script-src` strict) et CSP en Report-Only | `docker/nginx/default.conf` |
| Secrets | `APP_SECRET` et identifiants hors dépôt (`.env.local` ignoré par Git) | `.gitignore` |
| Webhook Stripe | Signature vérifiée par le SDK (406 sinon), corps limité à 256 Kio (nginx et Symfony), charge utile réduite, idempotence par identifiant d'événement, montant et devise contrôlés avant application, instance vérifiée, `manual_review` sans remboursement automatique | `StripeRequestParser`, `StripeCheckoutCompletedHandler`, `docker/nginx/` |

Points ouverts avant préproduction (voir `.claude/MEMORY.md`) : CSP avec nonces, certificat d'authenticité. Stripe (audit M3) : traité par l'ADR 0010, à valider avec un compte de test.

## 11. Données de démonstration (DEV uniquement)

- `doctrine:fixtures:load -n` appelle `AppFixtures`, qui vide `public/uploads/products/` puis lance `App\Story\AppStory` (catégories, produits, comptes, commandes).
- Les traductions de démo sont dans `src/Story/data/catalogue_translations.php` : 16 catégories (nom, slug, description en en, es, nl) et 52 produits (nom, description, provenance), lues par `CategoryStory` et `ProductStory`. Les factories acceptent un attribut `translations` ; par défaut, aucune traduction.
- Comptes : `admin@instruments.test` (`ROLE_ADMIN`) et `client@instruments.test` (`ROLE_USER`), mot de passe `password`. Ne jamais charger ces données hors développement.
- Les commandes de démo sont en `pending_payment`, `paid`, `shipped` ou `cancelled` (jamais en `cart`), dans des langues variées (`fr`, `en`, `es`, `nl`).

## 12. Tests

- Framework : PHPUnit (`phpunit.dist.xml`, échec sur deprecation, notice et warning), avec `zenstruck/foundry` (extension PHPUnit ; réinitialisation de la base par les tests qui en ont besoin).
- `tests/bootstrap.php` force `APP_ENV=test` : le conteneur `php` définit `APP_ENV=dev` et Foundry viderait sinon la base de développement.
- Base de test : `app_test` (suffixe `_test` ajouté par `when@test` dans `doctrine.yaml`). Sa création est aujourd'hui manuelle (voir `docker-setup.md`).
- Organisation : `tests/Admin/` (CRUD et transitions EasyAdmin), `tests/Controller/` (tests fonctionnels : panier, catalogue, slugs traduits, commande, paiement, sécurité, pages et routes par langue), `tests/Entity/`, `tests/I18n/` (langues, parité des catalogues, locale courante), `tests/Payment/` (passerelle, `PaymentProcessor`, verrou de version), `tests/Service/` (`CartService`, `OrderPlacer`, prix), `tests/Workflow/` (marking store, parcours du workflow), `tests/Security/` (`OrderVoter`), `tests/Validator/`, `tests/Dto/`, `tests/Story/` (données de démo), `tests/Support/` (`ActionLiveTrait`).
- Commande : `docker compose exec php php bin/phpunit` ; un seul fichier : `docker compose exec php php bin/phpunit tests/Workflow/OrderWorkflowTest.php`.
- Ne jamais lancer deux suites en parallèle : la base `app_test` est partagée.

## 13. Décisions et points ouverts

- Décisions : [ADR 0001 (catégories)](decisions/0001-structure-des-categories.md), [0002 (conventions)](decisions/0002-conventions-du-modele-de-donnees.md), [0003 (images)](decisions/0003-images-multiples-par-produit.md), [0004 (adresses)](decisions/0004-adresses-snapshot-dans-la-commande.md), [0005 (workflow et caisse)](decisions/0005-workflow-order-process-et-passage-en-caisse.md), [0006 (internationalisation)](decisions/0006-internationalisation.md), [0007 (annulation des commandes expirées)](decisions/0007-annulation-automatique-des-commandes-expirees.md), [0008 (mot de passe oublié)](decisions/0008-reinitialisation-du-mot-de-passe.md), [0009 (modification du profil)](decisions/0009-modification-du-profil.md), [0010 (paiement Stripe en mode test)](decisions/0010-paiement-stripe-mode-test.md).
- Points ouverts :
  - traductions en, es et nl rédigées par Claude, à relire par l'utilisateur (vouvoiement, vocabulaire, slugs de démo) ;
  - slugs de produit : non prévus (URL par UUID) ; langue préférée sur `User` reportée ;
  - certificat d'authenticité (booléen retenu, document joint à confirmer) ;
  - annulation automatique des commandes `pending_payment` expirées : implémentée (ADR 0007, section 6.1), à valider sur un serveur (préproduction) ;
  - Stripe en mode test : implémenté (section 7) ; à valider avec un compte de test réel (webhook, remboursements, `manual_review`) avant la préproduction ; pas de mode production prévu ;
