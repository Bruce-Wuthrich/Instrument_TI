# ADR 0009 — Modification du profil client

- **Statut** : acceptée (choix de l'utilisateur du 2026-12-13) ; révisée après l'audit de sécurité (voir « Révision 1 »)
- **Date** : 2026-12-13
- **Auteur** : agent `architecte`
- **Complète** : ADR 0002 (conventions du modèle), ADR 0006 (routes localisées, `access_control` par nom de route, révision R1 à R12) et ADR 0008 (réinitialisation du mot de passe : `StrongPassword`, `PasswordChangedMailer`, `ResetPasswordRequestRepository::removeRequests()`, comportement des sessions)
- **Dépend de** : ADR 0008 ; la branche `feature_19_modification_profil` est empilée sur `feature_18_mot_de_passe_oublie`

## Contexte

Un client connecté ne peut aujourd'hui ni corriger son nom, ni changer d'adresse email, ni changer son mot de passe autrement que par le parcours « mot de passe oublié » (ADR 0008). C'est le point 4 de la feuille de route décidée le 2026-12-10 (« modification du profil client »).

État du code au 2026-12-13 (branche `feature_19_modification_profil`, sur `f7d446c`) :

- `AccountController` (`#[IsGranted('ROLE_USER')]`) n'a qu'une action, `app_account` (`/compte`, `/account`, `/cuenta`, `/account`) : la liste « Mes commandes ».
- `access_control` : `{ route: '^app_(account|checkout|order_|fake_payment)', roles: ROLE_USER }` (ADR 0006, R1) : toute route dont le nom commence par `app_account` est déjà réservée aux utilisateurs connectés.
- `User` : email unique, normalisé `mb_strtolower(trim())` à l'inscription (`UserRegistration`, qui convertit la violation d'unicité concurrente en `App\Service\EmailAlreadyUsedException`) ; ni `EquatableInterface` ni `__serialize()` : l'entité est sérialisée telle quelle dans le jeton de session, et `ContextListener::hasUserChanged()` compare à chaque requête l'identifiant (email) et le hash du mot de passe avec la base (constat de l'ADR 0008, §4).
- ADR 0008 : contrainte composée `App\Validator\StrongPassword` (source unique des règles de mot de passe), `App\Service\Security\PasswordChangedMailer::send($user, $locale)`, `ResetPasswordRequestRepository::removeRequests($user)`, `PasswordResetter` (écriture en `wrapInTransaction()` sans lever d'exception à l'intérieur pour ne pas fermer l'EntityManager). Ses « Conséquences » demandaient explicitement que le changement d'email par l'utilisateur supprime les demandes de réinitialisation en cours.
- Limiteurs appliqués par des écouteurs `kernel.request` (`PaymentRateLimitListener`, priorité 7, après le pare-feu ; clé par utilisateur), réponse 429 avec `rate_limit/too_many_requests.html.twig` et `Retry-After`.
- Les emails de commande (`OrderConfirmationMailer`, `OrderCancellationMailer`) sont adressés à `$order->getCustomer()->getEmail()`, c'est-à-dire l'**email courant** du client : `Order` ne contient **aucun instantané de l'email** (les adresses `PostalAddress` de l'ADR 0004 n'en portent pas).

## Décision

### 1. Données modifiables

- Modifiables par le client : **prénom, nom, email, mot de passe**.
- Non modifiables ici : rôles (back-office seulement), langue préférée et suppression du compte (hors périmètre, voir plus bas).
- On modifie **toujours l'utilisateur connecté** (`#[CurrentUser]`) : aucun identifiant dans l'URL.

### 2. Deux pages et routes traduites

Deux actions ajoutées à `AccountController` (déjà `#[IsGranted('ROLE_USER')]`), couvertes par la règle `access_control` existante : **aucune modification de `security.yaml`**.

| Nom | fr | en | es | nl | Méthodes | Champs |
|---|---|---|---|---|---|---|
| `app_account_profile` | `/compte/profil` | `/account/profile` | `/cuenta/perfil` | `/account/profiel` | GET, POST | prénom, nom, email, mot de passe actuel |
| `app_account_password` | `/compte/mot-de-passe` | `/account/password` | `/cuenta/contrasena` | `/account/wachtwoord` | GET, POST | mot de passe actuel, nouveau mot de passe (`RepeatedType`) |

- Liens « Modifier mon profil » et « Changer mon mot de passe » sur `/compte` ; lien de retour vers `/compte` sur chaque page.
- Réponses : 200 en GET ; **422** si le formulaire soumis est invalide (CSRF compris : jeton absent ou faux → erreur, aucune écriture) ; succès → **redirection (PRG)** vers `app_account` avec un flash `success` traduit.
- **Aucune écriture si rien n'a changé** (comparaison après normalisation de l'email) : redirection avec un flash `info` « aucune modification ».
- Contrôleurs maigres : le contrôleur gère formulaire, session, flash et redirection ; la logique est dans les services du §5.

### 3. Formulaires sur DTO, jamais sur l'entité `User`

- DTO `App\Dto\Account\ProfileData` (prénom, nom, email, mot de passe actuel) et `App\Dto\Account\PasswordChangeData` (mot de passe actuel, nouveau mot de passe), classes finales à propriétés publiques comme `RegistrationData`, pré-remplis depuis l'utilisateur connecté (sauf les mots de passe, jamais réaffichés).
- **Le formulaire n'est jamais lié à l'entité `User`**, qui est l'objet du jeton de session : une soumission invalide ne doit pas laisser l'entité modifiée en mémoire, sinon le jeton serait sérialisé en fin de requête avec des valeurs jamais enregistrées (email non validé, par exemple).
- Contraintes du profil : celles de l'inscription pour le prénom, le nom et l'email (clés `validation.*` existantes).

### 4. Ré-authentification : mot de passe actuel pour l'email et le mot de passe seulement

- **Changement d'email** et **changement de mot de passe** : le mot de passe actuel est exigé, contrôlé par la contrainte maison `App\Validator\CurrentPassword` (et non `UserPassword` de Symfony, qui ne permet pas de compter les échecs : révision 1, B2), précédée de `NotBlank` dans un `Sequentially`. Messages : `validation.current_password_invalid` ; champ vide : `validation.current_password_required` sur la page profil, `validation.current_password_blank` sur la page mot de passe.
- **Prénom et nom seuls** : pas de mot de passe exigé.
- Page profil : groupe de validation **conditionnel** (callback `validation_groups`) ; le groupe `email_change`, qui porte `CurrentPassword`, n'est ajouté que si l'email normalisé (`EmailNormalizer`, des deux côtés) diffère de l'email actuel. Un changement de casse seule n'est pas un changement. Le champ « mot de passe actuel » n'est donc pas `required` en HTML sur cette page, et son texte d'aide l'explique.
- Nouveau mot de passe : `#[StrongPassword]` (ADR 0008, source unique des règles) **et** différent de l'actuel, par une contrainte dédiée `App\Validator\NotCurrentPassword` qui vérifie avec `UserPasswordHasherInterface::isPasswordValid()` sur l'utilisateur connecté (message `validation.password_same_as_current`). Cette contrainte est dans un groupe `NotCurrent` évalué **après** le groupe par défaut (`#[Assert\GroupSequence]` sur `PasswordChangeData`) : elle n'est évaluée que si le mot de passe actuel a été prouvé (révision 1, B1). Confirmation par `RepeatedType` (`validation.password_mismatch`, `autocomplete="new-password"`, `always_empty`).

### 5. Services : `App\Service\Account\ProfileUpdater` et `App\Service\Account\PasswordChanger`

Deux services (ou un seul `AccountUpdater`, au choix de `dev-symfony`), la logique restant hors du contrôleur. Écritures dans `wrapInTransaction()`, **sans lever d'exception à l'intérieur** quand c'est évitable (elle fermerait l'EntityManager), dans le style de `PasswordResetter`.

**Profil (prénom, nom, email)** :

1. Email normalisé par `App\Security\EmailNormalizer` (`mb_strtolower(trim())`), source unique partagée avec l'inscription (révision 1, B3) ; l'email en base est lui aussi normalisé avant comparaison.
2. Rien n'a changé → aucune écriture (§2).
3. Dans la transaction : mise à jour de l'entité, flush ; si l'email a changé, `ResetPasswordRequestRepository::removeRequests($user)` (les liens de réinitialisation envoyés à l'ancienne adresse deviennent inutilisables).
4. Après le commit, si l'email a changé : avis à l'**ancienne** adresse (§7).
5. Journal `info` avec l'UUID de l'utilisateur seulement.

**Mot de passe** :

1. Hash par `UserPasswordHasherInterface`.
2. Dans la transaction : `setPassword()`, flush, `removeRequests($user)` (comme `app:user:password` et `PasswordResetter`).
3. Après le commit : `PasswordChangedMailer::send($user, $locale)` (ADR 0008, réutilisé tel quel).
4. Journal `info` avec l'UUID seulement.

Une erreur d'envoi d'email est journalisée (UUID, classe et code de l'exception seulement, jamais son message : révision 1, I4) et **n'annule pas** la modification (même politique que les emails de commande et l'ADR 0008).

### 6. Unicité de l'email et course à l'écriture

- **Contrôle applicatif** excluant l'utilisateur lui-même : contrainte `App\Validator\EmailAvailable` sur le DTO, qui cherche l'email normalisé par `EmailNormalizer` ; message `validation.email_taken` existant. `UniqueEntity` n'est pas utilisable sur le DTO (il signalerait l'email actuel du client comme déjà pris).
- **Filet de sécurité** : deux comptes qui prennent la même adresse entre la validation et l'écriture → `UniqueConstraintViolationException` → `App\Service\EmailAlreadyUsedException` (existante) → erreur sur le champ email, réponse **422**.
- Dans ce cas, **les anciennes valeurs sont restaurées sur l'entité `User`** avant le rendu de la page (sinon le jeton serait sérialisé avec le nouvel email, jamais enregistré). L'EntityManager étant fermé après l'exception, il est réinitialisé (`ManagerRegistry::resetManager()` ou équivalent) pour que le rendu de la page (menu des catégories) fonctionne. Ce cas est couvert par un test.

### 7. Avis de changement d'email : `App\Service\Account\EmailChangedMailer`

- Envoyé après le commit à l'**ancienne adresse** (passée explicitement au mailer, l'entité portant déjà la nouvelle), gabarit `templates/email/email_changed.html.twig`, sur le modèle de `PasswordChangedMailer` (expéditeur `%app.mailer_from%`, sujet traduit, `->locale()`, contexte scalaire, envoi par `MailerInterface`) ; `replyTo` vers l'adresse de support `%app.support_email%` (`config/services.yaml`, `support@instruments.test`).
- Langue : celle de la requête, via `App\I18n\CurrentLocale`.
- Contenu : l'adresse du compte a été modifiée et cette adresse ne recevra plus les messages de la boutique ; si ce n'est pas vous, écrire **à l'adresse de support** (affichée dans l'email) ou répondre à l'email. Il ne conseille **pas** de faire une demande de réinitialisation : l'ancienne adresse n'étant plus liée à aucun compte, le parcours « mot de passe oublié » serait inopérant (révision 1, M1). **Aucun lien d'action**, et **la nouvelle adresse n'est jamais affichée en clair** (au plus une forme masquée, si elle reste simple).
- Aucun email n'est envoyé à la nouvelle adresse (voir « Alternatives écartées »).

### 8. Sessions

- Après un changement d'**email** ou de **mot de passe** réussi : `$request->getSession()->migrate(true)` (nouvel identifiant de session, l'ancien est détruit). L'utilisateur **reste connecté** dans la session courante : le jeton contient la même instance `User`, mise à jour, et sera sérialisé avec les nouvelles valeurs.
- **Les autres sessions** du compte sont invalidées par le mécanisme natif du pare-feu : à leur requête suivante, `ContextListener::hasUserChanged()` constate un identifiant (email) ou un hash différent et les déconnecte. Pas d'`EquatableInterface` ; `User::__serialize()` place en session l'empreinte crc32c du hash au lieu du hash (recommandation de Symfony 7.3+, que `hasUserChanged()` sait comparer : révision 1, I1). L'invariant de l'ADR 0008 (§4) s'applique toujours.
- **Prénom et nom** : ni migration ni invalidation.

### 9. Limiteur `account_update`

- `config/packages/rate_limiter.yaml` : `account_update`, `sliding_window`, **5 POST par 15 minutes**, clé **par utilisateur et par page** (`profile:<uuid>`, `password:<uuid>`).
- Écouteur `kernel.request` sur le modèle de `PaymentRateLimitListener` (priorité 7, après le pare-feu), ou ajout à cet écouteur si c'est plus propre. Il compte **toutes** les soumissions POST, y compris invalides (il protège aussi la vérification du mot de passe actuel).
- Refus : 429 avec `rate_limit/too_many_requests.html.twig` et `Retry-After`, sans effet de bord. Le GET n'est pas limité.
- Second limiteur `account_password_failures` (révision 1, B2) : `fixed_window`, **20 échecs du mot de passe actuel par 24 h**, clé par utilisateur, **partagé** par les deux pages ; consommé par `CurrentPasswordValidator` (via `App\Service\Account\PasswordAttemptGuard`) sur un échec réel seulement (pas sur un champ vide). Épuisé, `AccountRateLimitListener` refuse les POST des deux pages en 429 sans évaluer le mot de passe ni consommer `account_update`.

### 10. Journaux

`logger->info()` avec l'**UUID** de l'utilisateur seulement : jamais l'ancienne ni la nouvelle adresse, jamais un mot de passe. Échecs d'envoi (`logger->error()`) : UUID, classe et code de l'exception, jamais son message (qui peut contenir l'adresse).

### 11. Accessibilité

- Un `<h1>` et un titre de page par page ; libellés explicites.
- `autocomplete` : `given-name`, `family-name`, `email`, `current-password`, `new-password`.
- Textes d'aide reliés aux champs (option `help` du formulaire → `aria-describedby`) : page profil, « mot de passe actuel requis seulement pour changer l'email » ; page mot de passe, les règles (10 caractères minimum, etc.).
- `aria-invalid="true"` sur les champs en erreur, **dans ces deux gabarits** ; le thème de formulaire global n'est pas modifié (voir « Hors périmètre »).
- Aucun JavaScript inline (CSP).

### 12. Traductions

- Toutes les nouvelles clés en **fr, en, es, nl** (vouvoiement : es « usted », nl « u »), messages ICU, clés abstraites, aucun texte en dur dans les gabarits.
- Domaine `messages` : blocs `account.*` / `profile.*` (titres, libellés, aides, liens, flashs) et `email.email_changed.*`. Domaine `validators` : `validation.current_password_required`, `validation.current_password_blank`, `validation.current_password_invalid`, `validation.password_same_as_current`, et les autres nouvelles clés éventuelles.
- `TranslationParityTest`, `lint:translations` et `.github/scripts/check-translations.sh` doivent passer. Le back-office (français seul) n'est pas modifié.
- Traductions en/es/nl rédigées par Claude, à relire par l'utilisateur.

### 13. Schéma : aucune migration

Aucune colonne ni table nouvelle : les champs existent sur `User`, les demandes de réinitialisation dans `reset_password_request` (ADR 0008).

## Invariants préservés

- **UUID** : aucun identifiant dans les URL des deux pages ; UUID seul dans les journaux.
- **Mots de passe** : hash uniquement, mot de passe en clair limité aux DTO éphémères ; règles uniques (`StrongPassword`).
- **CSRF** sur les deux formulaires ; routes sous la règle `access_control` existante (préfixe `app_account`, ADR 0006, R1).
- **Contrôleurs maigres**, DTO validés, injection par promotion de propriétés `private readonly`.
- **Emails après commit**, contexte scalaire, erreurs d'envoi non bloquantes.
- **Montants en centimes, instantané `OrderItem`, transitions via le workflow `order_process`, `PaymentGatewayInterface`** : non concernés, inchangés.

## Alternatives écartées

- **Confirmation de la nouvelle adresse par un lien** (email changé seulement après clic) : il faudrait une table ou un jeton de plus, un état « email en attente » et un parcours complet pour un démonstrateur sans vérification d'email à l'inscription (décision du 2026-12-03) ; le mot de passe actuel et l'avis à l'ancienne adresse suffisent ici.
- **Mot de passe actuel toujours exigé**, même pour le prénom et le nom : friction sans gain de sécurité, ces champs n'ouvrent aucun accès.
- **Formulaire lié à l'entité `User`** : l'entité est l'objet du jeton de session ; une soumission invalide la laisserait modifiée en mémoire et sérialisée en session (§3).
- **Page unique** (profil et mot de passe ensemble) : mélange un changement sans ré-authentification et un changement avec, complique la validation conditionnelle et le message de succès ; deux pages courtes sont plus lisibles et plus accessibles.
- **Événement `UserEmailChangedEvent`** pour supprimer les demandes de réinitialisation sans dépendre de l'ADR 0008 : devenu inutile, la branche étant empilée sur la 18 ; `ResetPasswordRequestRepository::removeRequests()` est appelé directement dans la transaction (plus simple et atomique).
- **`UniqueEntity` sur le DTO** : signalerait l'email actuel du client comme déjà utilisé (§6).

## Hors périmètre

- **Langue préférée** sur `User` (déjà reportée par l'ADR 0006).
- **Suppression du compte** par le client (la suppression d'un compte ayant des commandes reste interdite, décision du 2026-12-03).
- **Thème de formulaire global accessible** (`aria-invalid`, `aria-describedby` des erreurs pour tous les formulaires) : point « À faire » séparé ; seuls les deux gabarits de cette ADR le traitent localement.

## Conséquences

- Pas de migration ; nouvelles classes (DTO, contraintes `CurrentPassword`, `NotCurrentPassword` et `EmailAvailable`, services `ProfileUpdater`, `PasswordChanger`, `PasswordAttemptGuard`, `EmailChangedMailer`, `App\Security\EmailNormalizer`, écouteur `AccountRateLimitListener`), deux gabarits de page, un gabarit d'email, limiteurs `account_update` et `account_password_failures`, paramètre `app.support_email`, clés de traduction dans les quatre langues.
- **Les emails de commande suivent l'email courant** : `Order` ne contient aucun instantané de l'email, donc après un changement d'adresse, les emails de confirmation et d'annulation (y compris l'annulation automatique de l'ADR 0007) des commandes passées partent vers la nouvelle adresse. C'est le comportement voulu ; un instantané de l'email dans `Order` serait une décision distincte.
- Un changement d'email ou de mot de passe déconnecte les autres appareils à leur requête suivante (§8) ; le client reste connecté sur celui où il fait le changement.
- Les liens de réinitialisation en cours sont invalidés par tout changement d'email ou de mot de passe, quel qu'en soit l'auteur (client, administrateur depuis la révision P1 de l'ADR 0008, commande `app:user:password`).
- L'indication « un compte existe déjà avec cet email » sur la page profil permet à un client connecté de savoir si une adresse est inscrite : même risque d'énumération que l'inscription, déjà accepté (décision du 2026-12-03), freiné ici par la connexion obligatoire et le limiteur (accepté de nouveau à l'audit, I2).
- Avis à l'ancienne adresse et email « mot de passe modifié » asynchrones : rien n'est envoyé sans le worker (`docker compose restart worker` après modification des mailers).

### Tests à écrire (agent `testeur`)

Fonctionnels (`WebTestCase`, base `app_test`, transport `sync`) :

- Accès : anonyme → redirection vers la connexion pour les deux pages, dans les 4 langues ; routes présentes avec les chemins du §2 ; liens présents sur `/compte`.
- Profil : prénom / nom seuls sans mot de passe → 302 vers `app_account`, flash, valeurs en base, session non migrée ; email changé sans mot de passe ou avec un mauvais → 422, rien en base ; email changé avec le bon mot de passe → enregistré normalisé, demandes de réinitialisation supprimées, avis envoyé à l'**ancienne** adresse dans la langue de la requête, sans la nouvelle adresse en clair ni lien d'action ; changement de casse seule → aucune écriture, flash « aucune modification » ; rien changé → idem ; email d'un autre compte → 422 `validation.email_taken` ; son propre email → accepté.
- Course : violation d'unicité à l'écriture (simulée) → 422 sur le champ email, page rendue (menu des catégories compris), entité restaurée, requête suivante toujours connectée avec l'ancien email.
- Mot de passe : mauvais mot de passe actuel → 422 ; nouveau identique à l'actuel → 422 `validation.password_same_as_current` ; trop court / faible / confirmation différente → 422 avec les messages de l'inscription ; succès → connexion possible avec le nouveau, refusée avec l'ancien, demandes supprimées, email « mot de passe modifié ».
- Sessions : deux clients connectés au même compte ; changement d'email (puis, séparément, de mot de passe) par le premier → le premier reste connecté avec un nouvel identifiant de session, le second est anonyme à sa requête suivante ; changement du prénom → le second reste connecté.
- CSRF absent ou faux → aucune écriture.
- Limiteur : 6e POST en 15 min sur une page → 429 avec `Retry-After`, aucune écriture ; l'autre page reste accessible ; un autre utilisateur n'est pas affecté ; les POST invalides comptent.
- Accessibilité : `autocomplete`, `aria-describedby` des aides, `aria-invalid="true"` sur les champs en erreur, un seul `<h1>`.
- Journaux : ni l'ancienne ni la nouvelle adresse dans les enregistrements.

Unitaires / intégration : `NotCurrentPassword`, contrainte d'unicité excluant l'utilisateur, `ProfileUpdater` / `PasswordChanger` (aucune écriture si rien ne change, échec d'envoi d'email non bloquant), `EmailChangedMailer` (destinataire, langue, contenu). Traductions : `TranslationParityTest` et le script de la CI.

### Documentation à mettre à jour (agent `redacteur-docs`)

`docs/architecture/overview.md` (parcours du compte, sessions, limiteur), `README.md` si les parcours y sont listés.

### Ordre de réalisation proposé

1. `dev-symfony` : DTO, contraintes, services, mailer, contrôleur, formulaires, gabarits, limiteur, traductions fr/en/es/nl.
2. `testeur` : tests ci-dessus.
3. `auditeur-securite` : ré-authentification, sessions, course à l'écriture, avis, limiteur, journaux.
4. `redacteur-docs`, puis `verificateur`.

## Révision 1 (2026-12-13, audit)

Mise en conformité de l'ADR avec le code final, après le passage d'`auditeur-securite` et les correctifs de `dev-symfony`. Le corps de l'ADR (§4, §5, §6, §7, §8, §9, §10, §12, « Conséquences ») a été corrigé en conséquence ; cette section en garde la trace.

| Réf. | Constat de l'audit | Décision retenue |
|---|---|---|
| **M1** | L'avis à l'ancienne adresse conseillait de faire une demande de réinitialisation : inopérant, l'ancienne adresse n'est plus liée à aucun compte (le parcours « mot de passe oublié » ne trouve personne). | L'avis ne mentionne plus la réinitialisation ; il donne une **adresse de support** (`app.support_email`, `support@instruments.test` dans `config/services.yaml`) et `replyTo` vers elle (`EmailChangedMailer`). Toujours sans lien d'action ni nouvelle adresse en clair. |
| **B1** | La page mot de passe pouvait répondre à la fois « mot de passe actuel incorrect » et « identique à l'actuel » : double oracle sur le mot de passe actuel. | `PasswordChangeData` porte `#[Assert\GroupSequence(['PasswordChangeData', 'NotCurrent'])]` : `NotCurrentPassword` (groupe `NotCurrent`) n'est évaluée que si le groupe par défaut (mot de passe actuel, robustesse) est valide. **Limite acceptée** : une erreur de robustesse du nouveau mot de passe masque l'erreur « identique à l'actuel » (l'utilisateur la verra à la soumission suivante). |
| **B2** | Le limiteur `account_update` (5 POST / 15 min) laisse environ 480 essais du mot de passe actuel par jour et par page depuis une session volée. | Second limiteur `account_password_failures` (`fixed_window`, 20 échecs / 24 h, clé `user:<uuid>`), partagé par les deux pages, consommé **seulement** sur un échec réel du mot de passe actuel. `UserPassword` remplacé par `App\Validator\CurrentPassword` (+ `CurrentPasswordValidator`) qui enregistre l'échec via `App\Service\Account\PasswordAttemptGuard`. Épuisé : `AccountRateLimitListener` renvoie 429 (avec `Retry-After`) sur les POST des deux pages, sans évaluer le mot de passe. |
| **B3** | Normalisation de l'email dupliquée (`mb_strtolower(trim())` à plusieurs endroits) et absente du back-office (`strcasecmp`, email enregistré tel que saisi). | `App\Security\EmailNormalizer::normalize()`, **source unique** : inscription (`UserRegistration`), mot de passe oublié (`PasswordResetRequester`), profil (callback `validation_groups` de `ProfileFormType` et `ProfileUpdater`, qui normalisent **les deux côtés** de la comparaison), `EmailAvailableValidator`, back-office (`UserCrudController` normalise à l'enregistrement et compare sur la forme normalisée). **Aucune migration de données** : un email existant non normalisé reste en base tel quel et n'est normalisé qu'à sa prochaine modification ; un changement de casse seule n'est pas un changement. |
| **I1** | Le hash du mot de passe était sérialisé tel quel dans la session. | `User::__serialize()` remplace le hash par son empreinte crc32c (recommandation de Symfony 7.3+) ; `ContextListener::hasUserChanged()` sait la comparer, l'invalidation des autres sessions (§8) est conservée. |
| **I2** | Énumération des comptes par le message d'unicité de l'email. | Acceptée sans changement (même risque que l'inscription, décision du 2026-12-03 ; connexion obligatoire et limiteurs). |
| **I3** | Nouvelle adresse non vérifiée. | Acceptée sans changement (décision « pas de vérification d'email » du 2026-12-03 ; alternative déjà écartée ci-dessus). |
| **I4** | Les journaux d'échec d'envoi contenaient le message de l'exception (qui peut contenir une adresse). | Journaux limités à l'UUID, à la classe et au code de l'exception. |

Corrections hors audit, relevées pendant les tests :

- Champs vides du profil (prénom, nom, email) : `empty_data => ''` dans `ProfileFormType`, la soumission donne un **422** avec les messages de validation, et non plus une erreur 500 (type `string` non nul du DTO).
- Clé distincte `validation.current_password_blank` (« Le mot de passe actuel est obligatoire. ») sur la page mot de passe ; `validation.current_password_required` reste propre à la page profil (elle parle du changement d'email).

### Alternative écartée par cette révision

- **Lien d'annulation signé dans l'avis** (« ce n'est pas moi » rétablissant l'ancienne adresse) : il faudrait un jeton à usage unique et à durée limitée, son stockage, une route publique et la gestion des conflits (ancienne adresse reprise entre-temps, mot de passe changé par l'attaquant) ; écarté pour ce démonstrateur, l'adresse de support suffit. **Évolution possible**, à rouvrir si l'on ajoute la vérification d'email.

### Tests de la révision (agent `testeur`)

Déjà couverts au moment de la révision : champs vides du profil → 422 (`testPrenomOuNomVideRendEn422`, `testUnEmailVideRendEn422`) ; changement de casse seule et unicité insensible à la casse (`AccountProfileTest`, `EmailAvailableValidatorTest`) ; adresse de support dans l'avis (`testLAvisEstDansLaLangueDeLaRequete`).

À écrire (aucun test trouvé dans `tests/` à la date de la révision) :

- B1 : mauvais mot de passe actuel + nouveau identique à l'actuel → seule l'erreur `validation.current_password_invalid`, jamais `validation.password_same_as_current` ; mot de passe actuel vide → `validation.current_password_blank`.
- B2 : échecs comptés sur les deux pages et partagés, pas sur un champ vide ni sur un succès ; compteur épuisé (20 échecs) → 429 avec `Retry-After` sur les POST des deux pages, mot de passe non évalué, `account_update` non consommé ; GET toujours accessible ; autre utilisateur non affecté ; tests unitaires de `PasswordAttemptGuard` et `CurrentPasswordValidator`.
- B3 : `EmailNormalizer` (unitaire) ; email en base non normalisé + saisie de la même adresse normalisée → aucun changement ; back-office : email enregistré normalisé, changement de casse seule non traité comme un changement d'email (demandes de réinitialisation conservées).
- M1 : l'avis porte un `Reply-To` vers `app.support_email`, aucun lien, aucune mention de la réinitialisation.
- I1 : la session sérialisée ne contient pas le hash ; un changement de mot de passe déconnecte toujours les autres sessions (`AccountSessionsTest`).
- I4 : journal d'échec d'envoi sans le message de l'exception.

### À faire

- **Changement d'email par un administrateur** (`UserCrudController`) : les demandes de réinitialisation sont bien supprimées, mais **aucun avis n'est envoyé à l'ancienne adresse** et **les sessions ne sont pas gérées explicitement** (les sessions du client sont déconnectées par `hasUserChanged()` à leur requête suivante, ce qui est voulu, mais rien n'est documenté ni testé de ce côté). À trancher : envoyer `EmailChangedMailer` (langue : celle du back-office ou une langue par défaut, faute de langue préférée sur `User`) et ajouter un test de déconnexion des sessions du client — agents `architecte` puis `dev-symfony`.
- Lien d'annulation signé dans l'avis (voir ci-dessus) : évolution possible, non planifiée.
- Adresse `app.support_email` fictive (`support@instruments.test`) : à remplacer par une vraie boîte, ou à capter par Mailpit, en préproduction — agent `devops`.
