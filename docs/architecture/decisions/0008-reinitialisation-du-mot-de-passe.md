# ADR 0008 — Réinitialisation du mot de passe (« mot de passe oublié »)

- **Statut** : acceptée (choix de l'utilisateur du 2026-12-13 ; voir « Réponses de l'utilisateur » en fin de document)
- **Date** : 2026-12-13
- **Auteur** : agent `architecte`
- **Complète** : ADR 0002 (UUIDv7, conventions du modèle), ADR 0006 (routes localisées, `access_control` par nom de route, révision R1 à R12) et ADR 0007 (worker Messenger en dev et en préproduction, emails asynchrones)

## Contexte

Un client qui a oublié son mot de passe n'a aujourd'hui aucun recours : seul l'opérateur peut le changer avec `app:user:password` (point 3 de la feuille de route décidée le 2026-12-10, « À faire » de `.claude/MEMORY.md`).

État du code au 2026-12-13 (branche `feature_18_mot_de_passe_oublie`, depuis `main` à `800083b`) :

- `User` (UUIDv7, email unique normalisé en minuscules à l'inscription par `UserRegistration`, `setPassword()` attend un hash) implémente `UserInterface` et `PasswordAuthenticatedUserInterface`, **pas `EquatableInterface`**, et ne définit pas `__serialize()` : l'utilisateur est sérialisé tel quel (hash compris) dans le jeton de session. Vérifié dans `vendor/symfony/security-http/Firewall/ContextListener.php::hasUserChanged()` : à chaque requête, le hash en session est comparé au hash relu en base ; s'il diffère, la session est déconnectée.
- `RegistrationData` porte les contraintes du mot de passe (`NotBlank`, `Length` 10 à 4096, `PasswordStrength` MEDIUM, `NotCompromisedPassword` `skipOnError`, clés `validation.password_*` du domaine `validators`) ; `RegistrationFormType` utilise un `RepeatedType` (`validation.password_mismatch`). `NotCompromisedPassword` est désactivé en test (`config/packages/validator.yaml`).
- `access_control` : `{ route: '^app_(account|checkout|order_|fake_payment)', roles: ROLE_USER }` (ADR 0006, R1 : préfixe non ancré à droite).
- CSRF sans état (`token_id: submit`, `config/packages/csrf.yaml`) ; limiteurs `registration`, `checkout_order`, `fake_payment` (`config/packages/rate_limiter.yaml`) appliqués par des écouteurs `kernel.request` (`RegistrationRateLimitListener`, `PaymentRateLimitListener`) qui rendent `rate_limit/too_many_requests.html.twig` en 429 avec `Retry-After`.
- Messenger : transport `async` (Doctrine, `auto_setup=0`), consommé par le service `worker` en dev et en préproduction ; le test passe `SendEmailMessage` en `sync`. Les URL absolues hors requête utilisent `framework.router.default_uri` (`DEFAULT_URI`) ; `OrderCancellationMailer` en est le modèle (contexte scalaire, `->locale()`, `UrlGeneratorInterface::ABSOLUTE_URL`).
- En-têtes nginx (dev et prod) : `Referrer-Policy: strict-origin-when-cross-origin`.
- `symfony/clock` est installé (ADR 0007) ; doctrine/orm 3.8.

Bundle retenu : **`symfonycasts/reset-password-bundle` v1.26.1** (dernière version stable au 2026-12-13, vérifiée par `composer show -a` dans le conteneur ; la branche `2.x-dev` n'est pas publiée en version stable). Exigences : PHP ≥ 8.1.10, `symfony/config|dependency-injection|http-kernel|property-access` `^5.4|^6|^7|^8`, `symfony/clock` `^6.3|^7|^8` : **compatible Symfony 7.4 et PHP 8.5**. Points relevés dans les sources de la v1.26.1 :

- Jeton public de 40 caractères alphanumériques = sélecteur (20) + vérificateur (20) ; en base, seuls le sélecteur et un HMAC-SHA256 (clé `%kernel.secret%`) de `[vérificateur, identifiant utilisateur, expiration]` sont stockés ; comparaison `hash_equals`.
- `ResetPasswordRequestTrait` mappe `selector` (20), `hashedToken` (100), `requestedAt`, `expiresAt` en attributs Doctrine ; l'identifiant et la relation `user` sont à la charge de l'entité.
- `ResetPasswordRequestRepositoryTrait` passe l'identifiant `Uuid` de l'utilisateur en paramètre typé `uuid` ; tri via `\SortDirection` avec doctrine/orm ≥ 3.7 (pas de dépréciation chez nous) ; `removeResetPasswordRequest()` et `removeRequests($user)` suppriment **toutes** les demandes de l'utilisateur.
- Le ramasse-miettes (`enable_garbage_collection`) s'exécute à chaque `generateResetToken()` et `validateTokenAndFetchUser()` et ne supprime que les demandes **expirées depuis plus d'une semaine** ; la commande `reset-password:remove-expired` fait de même à la demande.
- L'horloge utilisée est `Symfony\Component\Clock\Clock::get()` : `ClockSensitiveTrait::mockTime()` agit sur le bundle dans les tests.
- Exceptions : `InvalidResetPasswordTokenException`, `ExpiredResetPasswordTokenException`, `TooManyPasswordRequestsException` (toutes `ResetPasswordExceptionInterface`, `getReason()` en anglais, traduites par le domaine `ResetPasswordBundle` du bundle).

## Décision

### 1. Bundle et persistance

- `composer require symfonycasts/reset-password-bundle:^1.26` (agent `dev-symfony`). **Aucun `make:reset-password`** : toutes les classes sont écrites à la main. La recette Flex crée `config/packages/reset_password.yaml` qui référence `App\Repository\ResetPasswordRequestRepository` : créer l'entité et le dépôt dans le même lot que l'installation, sinon le conteneur ne compile pas.
- Configuration :

  ```yaml
  symfonycasts_reset_password:
      request_password_repository: App\Repository\ResetPasswordRequestRepository
      lifetime: 3600          # lien valable 1 h
      throttle_limit: 900     # 15 min entre deux demandes d'un même compte
      enable_garbage_collection: true
  ```

- Entité `App\Entity\ResetPasswordRequest` (table `reset_password_request`), `implements ResetPasswordRequestInterface`, `use ResetPasswordRequestTrait` :
  - `id` : `Uuid`, type Doctrine `uuid`, `new UuidV7()` dans le constructeur (ADR 0002) ;
  - `user` : `ManyToOne(User::class)`, `JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')` (la demande disparaît avec le compte ; exception assumée à la règle « FK `RESTRICT` par défaut » de l'ADR 0002, comme les tables de traduction) ;
  - constructeur `(User $user, \DateTimeInterface $expiresAt, string $selector, string $hashedToken)` qui appelle `initialize()` du trait ; `getUser(): User` ; aucun setter ;
  - index `idx_reset_password_request_selector` sur `selector` (recherche par sélecteur à chaque validation ; non unique, la collision de 20 caractères aléatoires étant négligeable).
- Dépôt `App\Repository\ResetPasswordRequestRepository` : `ServiceEntityRepository`, `implements ResetPasswordRequestRepositoryInterface`, `use ResetPasswordRequestRepositoryTrait`, plus `createResetPasswordRequest()` (seule méthode à écrire).
- **Une migration** (agent `migrations`) : création de la table, FK vers `` `user` `` en `ON DELETE CASCADE`, index du sélecteur. Rien d'autre ne change dans le schéma.
- Remarque : la collation de la colonne `selector` est insensible à la casse (MariaDB) ; sans effet sur la sécurité, le vérificateur étant comparé exactement (`hash_equals` sur le HMAC).

### 2. Routes et contrôleur `App\Controller\ResetPasswordController`

Contrôleur maigre, `AbstractController`, dans `src/Controller/` (donc préfixé `/fr`, `/en`, `/es`, `/nl` par `config/routes.yaml`). Noms de route hors des préfixes protégés (`app_account`, `app_checkout`, `app_order_`, `app_fake_payment`) : pages publiques, aucune règle `access_control` à ajouter.

| Nom | fr | en | es | nl | Méthodes |
|---|---|---|---|---|---|
| `app_forgot_password_request` | `/mot-de-passe-oublie` | `/forgot-password` | `/contrasena-olvidada` | `/wachtwoord-vergeten` | GET, POST |
| `app_forgot_password_check_email` | `/mot-de-passe-oublie/email-envoye` | `/forgot-password/check-email` | `/contrasena-olvidada/correo-enviado` | `/wachtwoord-vergeten/email-verzonden` | GET |
| `app_reset_password` | `/reinitialiser-mot-de-passe/{token?}` | `/reset-password/{token?}` | `/restablecer-contrasena/{token?}` | `/wachtwoord-herstellen/{token?}` | GET, POST |

Règles communes aux trois actions :

- utilisateur déjà connecté → redirection vers `app_home` (comme `app_login` et `app_register`) ;
- réponse avec `Cache-Control: no-store` (posé par le contrôleur ; la directive survit à l'en-tête automatique de session de `AbstractSessionListener`, qui ajoute `private, must-revalidate, max-age=0` sans retirer `no-store` ; un test le vérifie) ;
- formulaires Symfony avec CSRF sans état (`token_id: submit`), statut 422 si le formulaire soumis est invalide (comme l'inscription).

**`app_forgot_password_request`** : formulaire `ForgotPasswordFormType` sur le DTO `ForgotPasswordData`. S'il est valide, le contrôleur appelle `PasswordResetRequester::request($data, $currentLocale->get())` (§3), puis **redirige toujours** vers `app_forgot_password_check_email`, que l'email existe ou non.

**`app_forgot_password_check_email`** : page statique « si un compte existe pour cette adresse, un email vient d'être envoyé ; le lien est valable 1 heure ; pensez aux courriers indésirables ». L'adresse saisie n'est pas réaffichée. La durée vient de `ResetPasswordHelperInterface::getTokenLifetime()` (en minutes ou en heures, pluriel ICU). Page accessible directement, sans condition de session (elle ne révèle rien).

**`app_reset_password`** :

- GET avec `{token}` : le jeton est stocké en session (clé dédiée, `App\Controller\ResetPasswordController::SESSION_TOKEN`) puis **redirection 302 vers la même route sans jeton**, avec `Referrer-Policy: no-referrer` (révision 2) : le jeton quitte la barre d'adresse et n'est jamais transmis en `Referer`. Un jeton de plus de 64 caractères n'est pas stocké (traité comme invalide). Le trait `ResetPasswordControllerTrait` du bundle n'est pas utilisé (il lit `$this->container` et stocke des objets en session) : la session est manipulée directement, trois lignes.
- GET sans jeton : jeton lu en session ; absent → flash `error` `security.reset_password.invalid_link` et redirection vers `app_forgot_password_request`. Présent → `ResetPasswordHelperInterface::validateTokenAndFetchUser()` ; en cas de `ResetPasswordExceptionInterface`, jeton retiré de la session, même flash, même redirection. Sinon, affichage du formulaire `ResetPasswordFormType` (DTO `ResetPasswordData`).
- POST : formulaire valide → `PasswordResetter::reset($token, $data->plainPassword, $locale)` (§4). Succès → jeton retiré de la session, `$request->getSession()->migrate(true)`, flash `success` `security.reset_password.success`, redirection vers `app_login`. **Aucune connexion automatique.** Jeton devenu invalide entre l'affichage et l'envoi (expiré, déjà utilisé) → même message unique et même redirection que ci-dessus.
- **Message unique** `security.reset_password.invalid_link` (« Ce lien de réinitialisation est invalide ou a expiré. Faites une nouvelle demande. ») quelle que soit la cause (jeton absent, mal formé, inconnu, expiré, déjà utilisé, utilisateur supprimé) : on ne distingue pas les causes.
- Le sélecteur de langue (`AlternateUrlGenerator`) ne porte jamais le jeton (il est en session) : changer de langue sur le formulaire le conserve.

### 3. Demande : message `PasswordResetRequested` traité par le worker

- `App\Service\Security\PasswordResetRequester::request(ForgotPasswordData $data, string $locale): void` :
  1. normalise l'email (`mb_strtolower(trim())`, comme `UserRegistration`) ;
  2. consomme le limiteur `password_reset_email` avec la clé `hash('sha256', $email)` (pas d'email en clair dans le cache des limiteurs) ; refus → `PasswordResetThrottledException` (avec `retryAfter`), que le contrôleur traduit en réponse 429 générique `rate_limit/too_many_requests.html.twig` avec `Retry-After`. Ce refus ne révèle rien : il s'applique de la même façon à une adresse inconnue ;
  3. `MessageBusInterface::dispatch(new PasswordResetRequested($email, Locales::normalize($locale)))`.
- `App\Message\PasswordResetRequested` : `final readonly class` avec deux chaînes (email normalisé, langue). Routage : `App\Message\PasswordResetRequested: async` ; **`sync` dans `when@test`** (même bloc que `SendEmailMessage`).
- `App\MessageHandler\PasswordResetRequestedHandler` (`#[AsMessageHandler]`) :
  1. `UserRepository::findOneBy(['email' => $email])` ; inconnu → retour silencieux (journal `debug` sans l'email) ;
  2. `ResetPasswordHelperInterface::generateResetToken($user)` ; `TooManyPasswordRequestsException` **avalée** → retour silencieux (journal `info` avec l'UUID de l'utilisateur seulement) ;
  3. `PasswordResetMailer::send($user, $token, $locale)`, envoi **synchrone** par le transport du mailer (révision 2) ; si l'envoi échoue, la demande tout juste créée est supprimée (`ResetPasswordRequestRepository::removeBySelector()`, révision P4) puis l'exception est relancée : Messenger réessaie le message `PasswordResetRequested` (3 fois) sans être bloqué par la limite des 15 minutes, chaque tentative générant un nouveau jeton.
- **Anti-énumération** : la réponse HTTP (redirection vers la même page, même délai) est identique pour une adresse connue, inconnue, limitée par le bundle ou appartenant à un administrateur ; le travail coûteux (recherche, HMAC, écriture, email) se fait hors de la requête, donc aucune différence de temps de réponse mesurable. Le message flash et la page ne mentionnent jamais l'existence d'un compte.
- Administrateurs : traités comme les clients (réponse 6). Pas de restriction de rôle dans le handler.

### 4. Réinitialisation : `App\Service\Security\PasswordResetter`

`reset(string $token, string $plainPassword, string $locale): void`, dépendances `ResetPasswordHelperInterface`, `ResetPasswordRequestRepository`, `UserPasswordHasherInterface`, `EntityManagerInterface`, `PasswordChangedMailer`, `LoggerInterface`.

1. *(Remplacé par la révision 2 : validation hors transaction, puis consommation conditionnelle sous verrou.)* Dans `wrapInTransaction()` : `validateTokenAndFetchUser($token)` (une `ResetPasswordExceptionInterface` est convertie en `InvalidPasswordResetLinkException` propre à l'application, que le contrôleur traduit en message unique) ; `setPassword($hasher->hashPassword($user, $plainPassword))` ; flush ; `ResetPasswordRequestRepository::removeRequests($user)` (**toutes** les demandes de l'utilisateur, pas seulement celle du jeton).
2. Après le commit : `PasswordChangedMailer::send($user, $locale)` ; une erreur d'envoi est journalisée (`error`, UUID seulement) et n'annule pas la réinitialisation (même politique que l'email de confirmation de commande).
3. Journal `info` « mot de passe réinitialisé » avec l'UUID de l'utilisateur, jamais l'email ni le mot de passe.

Concurrence : *(décision initiale, remplacée par la révision 2)* deux POST simultanés avec le même jeton pouvaient tous deux valider le jeton avant la suppression, le dernier mot de passe écrit l'emportant. Depuis la révision 2, une seule soumission aboutit.

**Autres sessions** : le hash change, donc `ContextListener::hasUserChanged()` déconnecte toutes les sessions ouvertes de ce compte à leur requête suivante (vérifié dans le vendor : `User` n'implémente pas `EquatableInterface`, le hash sérialisé est comparé). Un test fonctionnel le prouve (client A connecté, réinitialisation par client B, requête suivante de A → anonyme). **Invariant pour l'avenir** : si `User` implémente un jour `EquatableInterface` ou `__serialize()`, conserver la comparaison du mot de passe (ou de son empreinte `crc32c`, que `hasUserChanged()` sait aussi comparer).

### 5. Emails : `PasswordResetMailer` et `PasswordChangedMailer`

Dans `App\Service\Security\`, sur le modèle de `OrderCancellationMailer` : `TemplatedEmail`, expéditeur `%app.mailer_from%` avec nom traduit `email.sender_name`, sujet traduit, `->locale($locale)`, **contexte scalaire uniquement** (prénom, URL, durée), envoi par `MailerInterface` (donc via `async`, comme les autres emails) pour `PasswordChangedMailer` ; `PasswordResetMailer` envoie directement par `Symfony\Component\Mailer\Transport\TransportInterface` (révision 2).

- `PasswordResetMailer::send(User $user, ResetPasswordToken $token, string $locale)` : gabarit `templates/email/reset_password.html.twig` ; lien `app_reset_password` avec `token` et `_locale` ; durée de validité (`getTokenLifetime()`, 1 h) ; phrase « si vous n'êtes pas à l'origine de cette demande, ignorez cet email, votre mot de passe ne change pas ». Langue = langue de la demande transmise dans le message.
- `PasswordChangedMailer::send(User $user, string $locale)` : gabarit `templates/email/password_changed.html.twig` ; « votre mot de passe vient d'être modifié ; si ce n'est pas vous, faites une demande de réinitialisation » avec le lien absolu vers `app_forgot_password_request`. Langue = `_locale` de la requête courante (réponse 5), transmise par le contrôleur.
- **URL absolues, jamais d'après l'en-tête `Host`** : en dev et en préproduction, le handler tourne dans le worker, où le routeur utilise `default_uri` ; mais `PasswordChangedMailer` s'exécute dans une requête HTTP, et le handler aussi en test (`sync`). Les deux mailers passent donc par un petit service `App\Routing\PublicUrlGenerator` (`absolute(string $route, array $parameters): string`) qui, le temps de l'appel, remplace le `RequestContext` du routeur par `RequestContext::fromUri('%env(DEFAULT_URI)%')` puis restaure l'ancien (`try` / `finally`). Le lien ne dépend jamais de la requête, même si `trusted_hosts` était mal configuré. `OrderCancellationMailer` n'est pas modifié (il ne tourne que dans le worker).
- *(Décision initiale, levée par la révision 2.)* Le jeton en clair transitait par la table `messenger_messages` (et `failed` en cas d'échec) dans le `SendEmailMessage`. Depuis la révision 2, seul `PasswordResetRequested` (email et langue, sans jeton) y est écrit.

### 6. Limiteurs de débit

`config/packages/rate_limiter.yaml`, politique `sliding_window` :

- `password_reset_ip` : 5 par 15 minutes et par IP, sur le **POST** de `app_forgot_password_request` ;
- `password_reset_email` : 3 par heure et par email normalisé (clé hachée, §3), consommé par `PasswordResetRequester` après validation du formulaire (l'écouteur ne connaît pas encore l'email validé) ;
- `password_reset_submit` : 10 par 15 minutes et par IP, sur le **POST** de `app_reset_password`. Le jeton (40 caractères aléatoires, vérificateur HMAC) n'est pas devinable ; ce limiteur protège surtout le coût du hachage et les appels à l'API de `NotCompromisedPassword`.

Nouvel écouteur `App\EventListener\PasswordResetRateLimitListener` (`kernel.request`, priorité 8, sur le modèle de `RegistrationRateLimitListener`) pour les deux limiteurs par IP : POST seulement, `match` sur `_route` canonique, clé `getClientIp()`, réponse 429 `rate_limit/too_many_requests.html.twig` avec `Retry-After`. Le GET n'est pas limité (aucun effet de bord, sauf le ramasse-miettes du bundle).

### 7. Validation : contrainte composée `App\Validator\StrongPassword`

- `StrongPassword extends Assert\Compound` (attribut sur propriété) ; `getConstraints()` renvoie exactement les contraintes actuelles de `RegistrationData::$plainPassword` : `NotBlank(message: 'validation.password_required')`, `Length(min: 10, max: 4096, minMessage: 'validation.password_too_short')`, `PasswordStrength(minScore: STRENGTH_MEDIUM, message: 'validation.password_weak')`, `NotCompromisedPassword(message: 'validation.password_compromised', skipOnError: true)`.
- `RegistrationData::$plainPassword` passe à `#[StrongPassword]` (comportement et messages inchangés : les tests d'inscription existants servent de non-régression) ; `ResetPasswordData::$plainPassword` utilise la même contrainte.
- `ResetPasswordFormType` : `RepeatedType` de `PasswordType` comme l'inscription (`autocomplete="new-password"`, `invalid_message: 'validation.password_mismatch'`) ; le mot de passe n'est jamais réaffiché (`always_empty`).
- `ForgotPasswordData::$email` : `NotBlank`, `Email`, `Length(max: 180)` avec les clés `validation.email_*` existantes. Pas de `UniqueEntity` ni de recherche en base dans la validation (sinon énumération).
- DTO en classes finales à propriétés publiques, comme `RegistrationData` (le composant Form les hydrate).

### 8. Erreurs du bundle et traductions

- Le domaine de traduction `ResetPasswordBundle` livré par le bundle **n'est jamais utilisé** : ni `getReason()`, ni `MESSAGE_PROBLEM_*`. Les exceptions du bundle sont attrapées dans nos services et ramenées à nos propres clés : `security.reset_password.invalid_link` (toute `ResetPasswordExceptionInterface` lors de la validation), silence pour `TooManyPasswordRequestsException` (demande). Le texte anglais du bundle n'apparaît donc dans aucune langue, et notre CI de traduction (domaines `messages` et `validators`) couvre tous les messages affichés.
- Nouvelles clés dans les quatre catalogues `messages+intl-icu.{fr,en,es,nl}.yaml` (paramètres ICU, aucun texte en dur dans les gabarits) : `security.login.forgot_password` (lien sur la page de connexion), `security.forgot_password.*` (titre, aide, bouton, page « email envoyé », durée), `security.reset_password.*` (titre, aide, bouton, `invalid_link`, `success`), `email.reset_password.*`, `email.password_changed.*`. Les messages de validation réutilisent les clés `validation.*` existantes du domaine `validators`.
- Back-office non touché (français seul).
- Traductions en/es/nl rédigées par Claude, à relire par l'utilisateur (comme l'ADR 0006).

### 9. Commande `app:user:password`

Après la mise à jour du hash, `ResetPasswordRequestRepository::removeRequests($user)` supprime les demandes en cours de l'utilisateur (un lien déjà envoyé ne permet plus de changer le mot de passe fixé par l'opérateur). Le hash et la suppression dans une même transaction. Les autres règles de la commande ne changent pas (elle n'applique pas `StrongPassword` : décision non demandée, signalée en « Conséquences »).

### 10. Gabarits

- `templates/security/forgot_password_request.html.twig`, `forgot_password_check_email.html.twig`, `reset_password.html.twig` (mêmes blocs et styles que `login.html.twig` / `register.html.twig`) ;
- lien « Mot de passe oublié ? » dans `templates/security/login.html.twig` (`path('app_forgot_password_request')`, la langue courante est reprise automatiquement) ;
- `templates/email/reset_password.html.twig` et `password_changed.html.twig` (même gabarit de base que les emails de commande) ;
- 429 : `rate_limit/too_many_requests.html.twig` existant, sans nouveau gabarit.

## Invariants préservés

- **UUIDv7** : `ResetPasswordRequest.id` en UUIDv7 ; UUID seulement dans les journaux, jamais l'email, le jeton ni le mot de passe ; aucun identifiant séquentiel dans les URL (le jeton est aléatoire).
- **Mots de passe** : uniquement des hashs (`UserPasswordHasherInterface`, algorithme `auto`), mot de passe en clair limité au DTO éphémère ; mêmes règles de robustesse à l'inscription et à la réinitialisation (une seule source, `StrongPassword`).
- **CSRF** sur tous les formulaires ; routes publiques hors des préfixes protégés de l'`access_control` (ADR 0006, R1).
- **Contrôleurs maigres** : le contrôleur ne fait que formulaires, session et redirections ; la logique est dans `PasswordResetRequester`, le handler, `PasswordResetter` et les mailers.
- **Emails après commit** et asynchrones ; contexte scalaire uniquement.
- **Montants en centimes, snapshot `OrderItem`, transitions via le workflow `order_process`, `PaymentGatewayInterface`** : non concernés, inchangés.
- Aucun secret hors de `.env.local` : la clé de signature est `APP_SECRET` (déjà géré, `secrets:set` en préproduction).

## Alternatives écartées

- **`make:reset-password`** : génère un contrôleur épais, des textes en dur en anglais, l'utilisation de `getReason()` et du domaine `ResetPasswordBundle`, des identifiants auto-incrémentés ; tout serait à réécrire (réponse 1).
- **Implémentation maison sans bundle** : le bundle fournit déjà un jeton sélecteur / vérificateur, la limitation par compte et le ramasse-miettes, maintenus et compatibles Symfony 7.4 / 8 ; le réécrire serait une source d'erreurs cryptographiques.
- **Jeton signé sans état (`symfony/security` login links, `UriSigner`)** : pas d'usage unique ni de révocation sans stocker un état ; les login links connecteraient l'utilisateur, ce qui est refusé (réponse 4).
- **Traitement synchrone de la demande dans le contrôleur** : le temps de réponse diffère selon que le compte existe (recherche, HMAC, écriture, mise en file de l'email) ; énumération par mesure de temps (réponse 2).
- **`generateFakeResetToken()` pour afficher une date d'expiration identique** : inutile, la page « email envoyé » affiche la durée de configuration, identique pour tous.
- **Message d'erreur selon la cause (expiré / invalide / trop de demandes)** : aide un attaquant et complique les traductions ; message unique.
- **Connexion automatique après réinitialisation** : un lien intercepté donnerait directement une session ; la connexion explicite repasse par le `login_throttling` (réponse 4).
- **Clé du limiteur par email en clair** : l'adresse se retrouverait dans le cache des limiteurs ; un hash suffit.
- **Limiteur par email dans un écouteur `kernel.request`** : il faudrait relire et normaliser le champ brut du formulaire avant validation ; le service le fait après validation, au même endroit que la normalisation.
- **`ResetPasswordControllerTrait`** : dépend de `$this->container` et stocke des objets `ResetPasswordToken` sérialisés en session ; une clé de session scalaire suffit.
- **Domaine de traduction `ResetPasswordBundle`** : textes hors de notre contrôle, non couverts par la CI de traduction, sans néerlandais relu ; nos clés le remplacent (§8).
- **`EquatableInterface` sur `User` pour forcer la déconnexion** : inutile, le comportement par défaut compare déjà le hash (vérifié dans le vendor).
- **FK `RESTRICT` sur `user_id`** : bloquerait la suppression d'un compte sans commande par l'administrateur à cause d'une simple demande de réinitialisation.
- **Tâche planifiée de nettoyage (`reset-password:remove-expired` dans le Scheduler)** : le ramasse-miettes intégré suffit au volume attendu ; la commande reste disponible à la main.

## Conséquences

- Nouvelle dépendance `symfonycasts/reset-password-bundle` (v1.26.x), `composer.json` / `composer.lock` / `config/bundles.php` / `symfony.lock` modifiés, fichier `config/packages/reset_password.yaml` ; **une migration** (table `reset_password_request`).
- **Changer `APP_SECRET` invalide tous les liens en cours** (clé du HMAC) : acceptable (durée de vie 1 h), à mentionner dans `docs/devops/vps-preprod.md`.
- En dev comme en préproduction, **aucun email de réinitialisation sans le worker** ; après une modification du handler ou des mailers : `docker compose restart worker`. En préproduction de démonstration, les emails arrivent dans le Mailpit privé : le parcours n'est démontrable que par l'opérateur (tunnel SSH), ce qui empêche aussi un visiteur de prendre le contrôle des comptes de démo.
- Le message `PasswordResetRequested` (email et langue, jamais le jeton depuis la révision 2) est stocké temporairement dans `messenger_messages`, et dans `failed` en cas d'échec : purge périodique des `failed` (« À faire » existant) à appliquer.
- Les demandes expirées restent au plus une semaine en base avant le ramasse-miettes (comportement du bundle).
- `app:user:password` n'applique toujours que la longueur minimale de 10 caractères, pas `StrongPassword` : à aligner si l'utilisateur le souhaite (non tranché ici).
- Le changement d'email par l'utilisateur (modification du profil, point 4 de la feuille de route) devra lui aussi supprimer les demandes en cours (`removeRequests()`), sinon un lien envoyé à l'ancienne adresse resterait valable : à reprendre dans l'ADR du profil. L'édition de l'email par l'administrateur (EasyAdmin) a la même conséquence : à traiter dans le même lot ou signalé en « À faire ».

### Tests à écrire (agent `testeur`)

Fonctionnels (`WebTestCase`, base `app_test`, transport `sync`, `mockTime()` pour les durées) :

- Demande : adresse connue → 302 vers « email envoyé », un email dans la langue de la page (fr, en, es, nl), lien absolu commençant par `DEFAULT_URI`, chemin localisé, une ligne `reset_password_request` ; adresse inconnue → **même statut, même redirection, même page**, aucun email, aucune ligne ; deuxième demande dans les 15 min → même réponse, aucun second email ; après 15 min (`mockTime`) → nouvel email ; administrateur → email envoyé ; email invalide → 422 avec message traduit ; CSRF absent ou faux → refus ; utilisateur connecté → redirection vers l'accueil.
- Limiteurs : 6e POST par IP en 15 min → 429 avec `Retry-After` ; 4e demande pour un même email en 1 h → 429 (même pour une adresse inconnue) ; 11e POST de réinitialisation par IP → 429.
- Lien : GET avec jeton → 302 vers l'URL sans jeton, jeton en session ; formulaire affiché ; jeton faux, mal formé, trop long, expiré (après 1 h, `mockTime`), déjà utilisé, ou absent de la session → **même** flash `invalid_link` et même redirection ; `Cache-Control` contient `no-store` sur les trois pages.
- Réinitialisation : mot de passe valide → 302 vers `app_login` avec flash, pas de session authentifiée, connexion possible avec le nouveau mot de passe et refusée avec l'ancien, **toutes** les demandes de l'utilisateur supprimées, email « mot de passe modifié » dans la langue de la requête ; mot de passe trop court / faible / confirmation différente → 422 avec les mêmes messages que l'inscription ; réutilisation du lien après succès → `invalid_link`.
- Sessions : un second client connecté avec le même compte est déconnecté à sa requête suivante après la réinitialisation.
- Routes : les trois routes existent dans les quatre langues avec les chemins du §2 ; aucune ne correspond à l'expression de l'`access_control` (test sur le nom).
- `app:user:password` : supprime les demandes en cours (test dans `UserCommandsTest`).
- Suppression d'un utilisateur ayant une demande en cours : la demande disparaît (cascade).

Unitaires / intégration :

- `StrongPassword` : mêmes violations et mêmes messages que les contraintes actuelles (cas limites 9 / 10 caractères, mot de passe faible) ; `RegistrationData` inchangé (tests existants).
- `PasswordResetRequestedHandler` : utilisateur inconnu, limite du bundle (exception avalée, rien d'envoyé), succès, échec de l'envoi (demande supprimée, exception relancée).
- `PublicUrlGenerator` : URL fondée sur `DEFAULT_URI` même dans une requête avec un autre `Host`, contexte du routeur restauré après l'appel (y compris en cas d'exception).
- `PasswordResetter` : jeton invalide → `InvalidPasswordResetLinkException`, aucune écriture ; échec de l'email de confirmation → mot de passe changé quand même, erreur journalisée.
- Traductions : `TranslationParityTest`, `lint:translations` et `.github/scripts/check-translations.sh` couvrent les nouvelles clés.

### Documentation à mettre à jour (agent `redacteur-docs`)

`docs/architecture/database-schema.md` (table `reset_password_request`, FK en cascade), `docs/architecture/overview.md` (parcours, message asynchrone, anti-énumération), `docs/devops/vps-preprod.md` (worker obligatoire, effet d'un changement d'`APP_SECRET`), `README.md` si les parcours y sont listés.

### Ordre de réalisation proposé

1. `dev-symfony` : installation du bundle, entité, dépôt, configuration ; `migrations` : migration (dev et test).
2. `dev-symfony` : `StrongPassword` et bascule de `RegistrationData` (non-régression).
3. `dev-symfony` : message, handler, `PasswordResetRequester`, `PasswordResetter`, mailers, `PublicUrlGenerator`, contrôleur, formulaires, gabarits, limiteurs, `app:user:password`, routage Messenger ; traductions fr/en/es/nl.
4. `testeur` : tests ci-dessus.
5. `auditeur-securite` : audit du parcours (énumération, jeton, sessions, limiteurs, emails).
6. `redacteur-docs`, puis `verificateur`.

## Réponses de l'utilisateur (2026-12-13)

Choix validés :

1. **Bundle** `symfonycasts/reset-password-bundle`, classes écrites à la main (pas de `make:reset-password`) ; entité `App\Entity\ResetPasswordRequest` en UUIDv7, `ResetPasswordRequestTrait`, FK `user_id` → `user` en `ON DELETE CASCADE` ; dépôt avec `ResetPasswordRequestRepositoryTrait` ; une migration (§1).
2. **Demande traitée par le worker** : le contrôleur valide l'email et envoie `App\Message\PasswordResetRequested` (email normalisé, langue), routé `async` (`sync` en test), puis redirige toujours vers « email envoyé » ; le handler ne fait rien si l'utilisateur est inconnu ou si la demande est trop rapprochée (`TooManyPasswordRequestsException` avalée), sinon crée le jeton et envoie l'email dans la langue de la demande ; réponse identique dans tous les cas (§3).
3. **Durées** : lien valable 1 h (`lifetime: 3600`), 15 min entre deux demandes (`throttle_limit: 900`), ramasse-miettes activé (§1).
4. **Après réinitialisation** : pas de connexion automatique, redirection vers `app_login` avec un message ; toutes les demandes de l'utilisateur supprimées ; les autres sessions tombent car le hash change (vérifié : `User` n'implémente pas `EquatableInterface`) (§4).
5. **Email « mot de passe modifié »** envoyé après succès, dans la langue de la requête courante (§5).
6. **Administrateurs** autorisés à utiliser le parcours public (§3).
7. **`app:user:password`** supprime aussi les demandes de réinitialisation en cours de l'utilisateur (§9).
8. **Contrainte composée `App\Validator\StrongPassword`** (`Assert\Compound` : `NotBlank`, `Length` 10 à 4096, `PasswordStrength` MEDIUM, `NotCompromisedPassword` `skipOnError`), commune à `RegistrationData` et au nouveau DTO, mêmes clés `validation.password_*` (§7).

Points ajoutés par l'architecte, conformes au plan transmis et à confirmer à la relecture : limiteur `password_reset_submit` (10 / 15 min / IP) sur le POST de réinitialisation ; clé du limiteur par email hachée ; service `PublicUrlGenerator` pour garantir des liens fondés sur `DEFAULT_URI` même hors du worker ; suppression de la demande créée si la mise en file de l'email échoue (§3, §5, §6).

## Révision après audit (2026-12-13)

Aucun choix de fond ne change ; l'audit de sécurité a conduit aux correctifs suivants.

- **P1** : un changement d'email par l'administrateur (`UserCrudController::updateEntity`, comparaison sans tenir compte de la casse avec l'état d'origine de l'unité de travail) supprime les demandes de réinitialisation en cours, dans la même transaction que l'enregistrement (avec ou sans retrait de `ROLE_ADMIN`).
- **P3** : `plainPassword` des DTO `ResetPasswordData` et `RegistrationData` est `?string` (`null` par défaut) ; `StrongPassword` (`NotBlank`) renvoie un 422 au lieu d'une erreur 500 quand les deux champs sont vides.
- **P4** : en cas d'échec d'envoi, seule la demande créée est supprimée (`ResetPasswordRequestRepository::removeBySelector()`, sélecteur = 20 premiers caractères du jeton), car `removeResetRequest()` du bundle supprime toutes les demandes du compte ; l'échec du nettoyage est journalisé (UUID seulement) et l'exception d'origine est relancée.
- **I1** : le GET de `app_reset_password` est limité par IP par un limiteur distinct `password_reset_link` (30 / 15 min), large pour ne jamais bloquer le parcours normal (GET avec jeton, redirection, GET sans jeton : 3 appels au plus).
- **I2** : la clé du limiteur par email est `hash_hmac('sha256', email, kernel.secret)` au lieu d'un SHA-256 non salé.

## Révision 2 après revue (2026-12-13)

Quatre résultats de revue corrigés.

- **Referer** : la redirection 302 qui retire le jeton de l'URL porte `Referrer-Policy: no-referrer` (jeton valide, inconnu ou trop long). nginx (dev et prod) n'ajoute sa politique globale `strict-origin-when-cross-origin` que si Symfony n'en a pas posé (`map $upstream_http_referrer_policy $referrer_policy`) : sinon deux en-têtes seraient envoyés et le dernier, celui de nginx, l'emporterait. Caddy ne pose pas cet en-tête. Test : `ResetPasswordTest::testLaRedirectionQuiRetireLeJetonEstEnNoReferrer` (4 langues, un seul en-tête).
- **Jeton hors de la file Messenger** : `PasswordResetMailer` n'utilise plus `MailerInterface` (qui distribuait un `SendEmailMessage` routé `async`, sérialisé avec le jeton dans `messenger_messages`) mais `TransportInterface` (`mailer.transports`) : l'email part de façon synchrone depuis `PasswordResetRequestedHandler`, déjà exécuté par le worker. Le rendu Twig et le journal des emails des tests passent par l'événement `MessageEvent` du transport. Un échec d'envoi est relancé au handler, qui supprime la demande créée ; les nouvelles tentatives sont celles du message `PasswordResetRequested` (`async`, 3 tentatives). `PasswordChangedMailer` (sans jeton) reste asynchrone. Test : `PasswordResetRequestedHandlerTest::testLeJetonNEstJamaisSerialiseDansLaFileMessenger` (aucun `SendEmailMessage` sur le bus, ni jeton ni sélecteur dans le message sérialisé).
- **Une seule file** : il n'y a plus de second message en attente derrière `PasswordResetRequested` ; un lien ne peut plus être envoyé tardivement après sa génération (et donc déjà expiré). Une tentative rejouée (nouvelle tentative de Messenger ou `messenger:failed:retry`) génère un nouveau jeton, valable 1 h à partir de son envoi.
- **Consommation atomique du jeton** : `PasswordResetter::reset()` valide le jeton hors transaction (le bundle vérifie le HMAC), hache le nouveau mot de passe, puis, dans `wrapInTransaction()`, appelle `ResetPasswordRequestRepository::claim($selector, $user, $now)` : `DELETE` conditionnel (même sélecteur, même compte, `expiresAt > now`, horloge injectée). Le verrou de ligne pris par ce `DELETE` (InnoDB) fait attendre une soumission concurrente du même jeton jusqu'au commit, après quoi elle ne supprime rien : seule la soumission qui a consommé la demande change le mot de passe, puis supprime les autres demandes du compte (`removeRequests()`). L'autre reçoit `InvalidPasswordResetLinkException` (message unique « lien invalide ou expiré ») ; la transaction renvoie un booléen plutôt que de lever une exception, pour ne pas fermer l'EntityManager. Tests : `PasswordResetterTest::testDeuxSoumissionsSimultaneesDuMemeJetonUneSeuleAboutit` (entrelacement reproduit : la première soumission aboutit entre la validation et la consommation de la seconde) et `testUneDemandeExpireeAuMomentDeLaConsommationNEstPasConsommee`.

## Révision 3 après revue (2026-12-13) : jeton hors des journaux Monolog

- **Constat** : le journal « Matched route » du `RouterListener` (canal `request`, niveau `info`) contenait `route_parameters.token` et `request_uri` avec le jeton complet sur `app_reset_password` ; en production, le handler `fingers_crossed` tamponne ces enregistrements et les publie (`php://stderr`, JSON) dès qu'une erreur survient dans la même requête. Le message d'une `NotFoundHttpException` (segment en trop après le jeton) contenait aussi l'URL complète.
- **Correctif** : processeur Monolog `App\Log\ResetPasswordTokenProcessor` (`#[AsMonologProcessor]`, tous les canaux, tous les environnements). Processeur de logger : il s'exécute avant tout handler, donc avant le tampon de `fingers_crossed`. Il remplace par `***` `route_parameters.token` quand la route est `app_reset_password` (ou une variante localisée `app_reset_password.{langue}`), et le segment du jeton dans toute chaîne du message, du contexte et de `extra` contenant l'un des quatre chemins localisés (même motif que nginx et Caddy). Une exception du contexte dont le message (ou celui d'une exception précédente) contient un jeton est remplacée, pour le journal seulement, par `App\Log\MaskedException` : classe d'origine, message masqué, code, fichier et ligne conservés. Un enregistrement sans jeton est renvoyé inchangé (même instance), y compris le paramètre `token` d'une autre route.
- **Limite** : en dev et en test, le `DebugProcessor` du profileur peut garder une copie non masquée des journaux dans le profil de la requête (selon l'ordre des processeurs) ; le profileur n'existe pas en production. Les traces d'exception normalisées par Monolog ne contiennent pas les arguments des appels.
- **Tests** : `tests/Log/ResetPasswordTokenProcessorTest.php` (4 langues, message, `extra`, exceptions chaînées, journaux sans jeton inchangés) et `tests/Controller/ResetPasswordJournauxTest.php` (noyau réel, handler de capture sur les canaux `app`, `request`, `php`, `security` ; journal du routeur dans les 4 langues, exception non rattrapée après le routage avec l'URL dans son message (500), route introuvable avec un jeton (404)). Ni le jeton complet ni sa partie secrète (caractères 21 à 40) ne figurent dans les enregistrements formatés en JSON comme en production, traces comprises.
