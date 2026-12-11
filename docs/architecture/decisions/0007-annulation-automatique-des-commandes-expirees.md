# ADR 0007 — Annulation automatique des commandes en attente de paiement expirées

- **Statut** : acceptée (décisions de l'utilisateur du 2026-12-11, réponses aux questions comprises ; voir « Réponses de l'utilisateur » en fin de document)
- **Date** : 2026-12-11
- **Auteur** : agent `architecte`
- **Complète** : ADR 0005 (workflow `order_process`, transition `cancel`) et ADR 0006 (langue de la commande `orders.locale`)

## Contexte

L'ADR 0005 a créé les commandes directement en `pending_payment` (la place `cart` n'est jamais persistée), sans réservation de stock, et a prévu qu'une commande non payée soit annulée « plus tard ». Le paramètre `app.order_payment_ttl: 'PT24H'` existe dans `config/services.yaml` mais n'est lu par aucun code. Une commande `pending_payment` reste donc payable indéfiniment, et les commandes abandonnées s'accumulent.

État du code au 2026-12-11 (branche `feature_17_annulations_commandes`) :

- `Order::$createdAt` est fixé par le constructeur (`new \DateTimeImmutable()`, fuseau PHP `Europe/Paris`, colonne `DATETIME` sans fuseau) et ne change plus. Comme `cart` n'est jamais persistée, `createdAt` est l'instant d'entrée en `pending_payment`.
- Index existant `idx_orders_status` sur `orders.status`.
- `PaymentProcessor` verrouille la commande (`PESSIMISTIC_WRITE`) puis ses produits (UUID croissant), relit le statut, évalue `can('pay')` et applique `pay`. Son annulation (`Abandon`) verrouille la commande seule.
- `OrderTransitionHandler` (back-office) verrouille la commande seule avant `cancel` ; aucun email.
- `OrderConfirmationMailer` mémorise l'email pendant la transaction et l'envoie après le commit ; `SendEmailMessage` est routé vers `async` en production (service `worker` de `compose.prod.yaml`) mais **en `sync` en dev et en test** (`config/packages/messenger.yaml`).
- `symfony/clock` est présent (dépendance transitive), le service `clock` délègue à l'horloge globale (donc `ClockSensitiveTrait::mockTime()` agit sur les services) ; `symfony/scheduler` et `symfony/lock` ne sont pas installés.
- `framework.router.default_uri` est configuré (`DEFAULT_URI`) : des URL absolues peuvent être générées hors requête HTTP.

Décisions de l'utilisateur (2026-12-11) : commande console `app:orders:cancel-expired` appliquant `cancel` via le workflow, planifiée par Symfony Scheduler toutes les 15 minutes ; email traduit (langue `orders.locale`) au client, après commit et asynchrone, **pour l'annulation automatique seulement** ; paiement refusé pour une commande expirée même si la tâche n'est pas encore passée, avec un message flash traduit fr/en/es/nl ; service `worker` en dev (Scheduler + emails asynchrones), et le worker de préproduction consomme aussi le transport du Scheduler.

## Décision

### 1. Règle d'expiration et source unique : `App\Service\Order\OrderPaymentDeadline`

- Service sans état, injecté avec `ClockInterface` (`Symfony\Component\Clock\ClockInterface`) et `#[Autowire('%app.order_payment_ttl%')] string $ttl`.
- **TTL réglable par variable d'environnement** (réponse 5) : `ORDER_PAYMENT_TTL` (intervalle ISO 8601), défaut `PT24H` dans `.env`, borné de `PT5M` à `P7D` inclus (ni mois ni années, nombre entier de minutes ; durée convertie en un nombre fixe de secondes, donc `expiresAt()`, `isPassed()` et `cutoff()` sont exactement cohérents ; l'email indique le délai exact en heures ou en minutes), et `app.order_payment_ttl: '%env(ORDER_PAYMENT_TTL)%'` dans `config/services.yaml`. Surchargeable dans `.env.local` / `.env.prod.local` (par exemple un délai court pour une démonstration) ; en test, la valeur de `.env` (`PT24H`) s'applique.
- Le constructeur convertit le TTL en `\DateInterval` et **refuse** un intervalle invalide ou nul (`\InvalidArgumentException`) : une erreur de configuration fait échouer la construction du service (dès la première requête, commande ou passage du worker qui l'utilise), jamais un comportement silencieux.
- Méthodes :
  - `expiresAt(Order $order): \DateTimeImmutable` = `createdAt + TTL` ;
  - `isPassed(Order $order): bool` = `now >= expiresAt` (borne incluse : à 24 h pile, la commande est expirée) ;
  - `cutoff(): \DateTimeImmutable` = `now - TTL` (une commande est expirée si `createdAt <= cutoff`, même borne que `isPassed`).
- **Référence de temps : `createdAt`** (instant d'entrée en `pending_payment`, immuable). `updatedAt` est écarté : il bouge à chaque transition et à chaque `touch()`.
- **Les comparaisons se font en PHP** (horloge injectée), jamais avec `NOW()` SQL : le fuseau du serveur MariaDB peut différer de celui de PHP. Limite connue et acceptée : au passage à l'heure d'hiver, une heure locale est ambiguë dans la colonne `DATETIME`, soit un écart d'au plus une heure, une fois par an.
- `Order` n'est pas modifiée (pas de dépendance de l'entité à l'horloge) ; les tests fixent `createdAt` par la factory (voir lot 4).

### 2. Refus du paiement d'une commande expirée : garde `pay` du workflow

- Nouvelle garde dans `App\Workflow\OrderGuardSubscriber::guardPay()` : si `OrderPaymentDeadline::isPassed($order)`, blocage `TransitionBlocker('order.guard.payment_expired', 'order_payment_expired')`. Constante publique pour le code (`OrderGuardSubscriber::BLOCKER_PAYMENT_EXPIRED`).
- **Pourquoi dans le workflow plutôt que dans `PaymentProcessor`** :
  - toute application de `pay` est protégée, quel que soit l'appelant (passerelle factice aujourd'hui, webhook Stripe demain, factory, futur code), comme la garde de stock de l'ADR 0005 ;
  - la garde est évaluée par `PaymentProcessor::pay()` **après** le verrou `PESSIMISTIC_WRITE` et la relecture de la commande : c'est la vérification qui fait foi, sans fenêtre de course ;
  - le mécanisme existant (blocages → `BlockerMessageFactory` → messages traduits) est réutilisé.
- `PaymentProcessingResult` reçoit un drapeau `bool $expired = false`. Quand la liste des blocages contient `order_payment_expired`, `PaymentProcessor` renvoie `applied: false, expired: true` et **un seul message** (`order.guard.payment_expired`), sans les éventuels messages de stock.
- `FakePaymentController` : si `$result->expired`, flash `error` traduit puis redirection vers la page de la commande (et non vers la passerelle, qui refuserait de toute façon).
- **Voter `ORDER_PAY`** (`OrderVoter`) : refuse aussi une commande dont le délai est passé (même service). Effets : le bouton « Payer » disparaît de la page de commande et `GET` / `POST /paiement/{id}` redirigent avec le flash. Dans `FakePaymentController::notPayable()`, le flash est `order.guard.payment_expired` si la commande est `pending_payment` et expirée, sinon `payment.flash.not_pending` (inchangé). Le voter sert l'interface, la garde sous verrou reste l'autorité.
- Conséquence : l'issue « Abandon » du paiement factice n'est plus disponible sur une commande expirée (le voter la refuse) ; c'est la tâche planifiée qui l'annule, avec email.
- **Affichage sur la page de commande** (réponse 2) : pour une commande `pending_payment`, la page `order/show.html.twig` affiche l'échéance « à payer avant le … » (`OrderPaymentDeadline::expiresAt()`, exposée au gabarit par le contrôleur ou une fonction Twig, sans calcul dans le gabarit) et, si le délai est passé, une mention « délai dépassé » à la place du bouton « Payer ». Format de date actuel (`d/m/Y` + heure) en attendant la décision R6 de l'ADR 0006. Nouvelles clés traduites fr/en/es/nl (`order.show.payment_deadline` avec paramètre `{deadline}`, `order.show.payment_expired`).
- **Pas d'annulation « paresseuse »** au moment de la tentative de paiement : l'annulation et son email ne passent que par la tâche (un seul chemin, testable). Le client voit le statut « En attente de paiement » au plus 15 minutes de plus, sans bouton de paiement.

### 3. Annulation : service `App\Service\Order\ExpiredOrderCanceller`

- Dépendances : `OrderRepository`, `EntityManagerInterface`, `WorkflowInterface $orderProcessStateMachine`, `OrderPaymentDeadline`, `OrderCancellationMailer`, `LoggerInterface`.
- `OrderRepository::findExpiredPendingPaymentIds(\DateTimeImmutable $cutoff, int $limit): list<Uuid>` : `SELECT o.id` seulement, `status = pending_payment AND createdAt <= :cutoff`, tri `createdAt ASC, id ASC`, `setMaxResults($limit)`. Paramètres typés (`UuidType`, enum `OrderStatus`).
- **Une transaction par commande**, pas une transaction par lot : verrous courts, un client en train de payer n'attend jamais tout un lot, une erreur sur une commande n'annule pas les autres annulations déjà validées, et l'email part juste après le commit de sa commande.
- Pour chaque identifiant, dans `wrapInTransaction()` :
  1. `find(Order::class, $id, LockMode::PESSIMISTIC_WRITE)` (`SELECT … FOR UPDATE`) ;
  2. **revérification après verrou** : commande introuvable, statut ≠ `pending_payment` (payée entre-temps, annulée par l'admin ou par le client) ou délai non passé → ignorée (`skipped`) ;
  3. sinon `apply($order, 'cancel', ['reason' => 'payment_expired'])` (contexte prévu par l'ADR 0005, utile aux journaux) ; jamais de `setStatus()`.
  4. Aucune exception volontaire dans la transaction (même règle que `OrderTransitionHandler`) : l'issue est renvoyée.
- **Ordre des verrous** : la tâche ne verrouille que la commande, comme le paiement qui la verrouille en premier ; aucun interblocage possible. Si un paiement tient le verrou, la tâche attend (au plus `innodb_lock_wait_timeout`), relit, voit `paid` et ignore la commande ; si la tâche passe d'abord, le paiement relit `cancelled` et répond « déjà traitée » (`payment.flash.not_pending`).
- **Après le commit** de chaque commande annulée : `OrderCancellationMailer::sendExpired($order)` ; une erreur d'envoi (ou d'écriture du message dans le transport `async`) est journalisée et n'annule pas l'annulation (même politique que l'email de confirmation). Puis `EntityManager::clear()` pour borner la mémoire.
- **Erreur technique** (verrou expiré, base indisponible…) : `wrapInTransaction` annule et ferme l'`EntityManager` ; le service **arrête le lot**, journalise l'erreur et la remonte dans le rapport. La commande concernée sera reprise au passage suivant (15 min plus tard).
- **Taille de lot** : 200 commandes par passage (option `--limit`) ; si la limite est atteinte, un avertissement est journalisé et le reste est traité au passage suivant. Volume attendu très faible (sandbox).
- **Idempotence** : sélection sur `pending_payment`, revérification sous verrou, transition `cancel` impossible depuis `cancelled` ; un second passage, ou deux exécutions simultanées, n'annulent rien de plus et n'envoient aucun second email.
- **Aucun effet sur le stock** (pas de réservation, ADR 0005) ; les images archivées dans `public/uploads/orders/` sont conservées (instantané).
- Résultat : objet `readonly` `ExpiredOrdersReport` (identifiants annulés, nombre ignoré, erreur éventuelle, limite atteinte).
- **Journalisation** (logger par défaut, aucune donnée personnelle : ni email, ni nom, ni adresse) : `info` par commande annulée (`order` = UUID, `createdAt`, `expiresAt`), `info` récapitulatif (annulées, ignorées, durée), `warning` si limite atteinte, `error` en cas d'échec technique ou d'envoi d'email. L'`audit_trail` du workflow journalise déjà la transition.

### 4. Commande console `app:orders:cancel-expired`

- `App\Command\CancelExpiredOrdersCommand`, même style que les commandes existantes (`#[AsCommand]`, `__invoke()` avec `#[Option]`, `SymfonyStyle`) ; aucune logique : délègue à `ExpiredOrderCanceller`.
- Options : `--dry-run` (liste les UUID et dates de création des commandes candidates, sans verrou, sans transition, sans email) et `--limit=200` (entier ≥ 1).
- Codes de sortie : `SUCCESS` (y compris s'il n'y a rien à annuler), `FAILURE` si le rapport contient une erreur technique, `INVALID` si `--limit` est invalide.

### 5. Planification : Symfony Scheduler

- `composer require symfony/scheduler` et `composer require symfony/clock` (déjà utilisé directement par le code, aujourd'hui seulement transitif).
- Planning `App\Scheduler\MainSchedule` (`#[AsSchedule('default')]`, implémente `ScheduleProviderInterface`) : `RecurringMessage::every('15 minutes', new RunCommandMessage('app:orders:cancel-expired'))`. La commande est le seul point d'entrée : même comportement en manuel et en planifié. Transport généré : `scheduler_default`.
- **Ni `stateful()` ni `lock()`** :
  - chaque passage traite *toutes* les commandes expirées : un passage manqué (worker arrêté, redémarrage horaire) n'a pas besoin d'être rattrapé ; `stateful()` n'apporterait rien et demanderait un cache persistant (le conteneur de préproduction est en lecture seule) ;
  - un seul worker est prévu en dev comme en préproduction. Avec plusieurs workers, chacun produirait ses propres déclenchements : exécutions en double **sans danger** (idempotence et verrous, §3), seulement inutiles. Si l'on passe un jour à plusieurs workers, ajouter `->lock()` avec un magasin partagé (`symfony/lock`, magasin en base de données ; un magasin `flock` serait propre à chaque conteneur, donc inutile).
- Échec d'un passage : `RunCommandMessage` lève une exception, journalisée par le worker ; les messages du Scheduler ne sont ni réessayés ni envoyés dans `failed`, le passage suivant reprend.

### 6. Email d'annulation : `App\Service\Order\OrderCancellationMailer`

- Méthode `sendExpired(Order $order): void`, appelée après le commit par `ExpiredOrderCanceller`. `TemplatedEmail` dans la langue `Order::getLocale()` (sujet, expéditeur traduit `email.sender_name`, `->locale($locale)`), gabarit `templates/email/order_cancelled_expired.html.twig`, contexte **scalaire uniquement** (prénom, référence de commande, lignes, total formaté par `PriceFormatter`, durée du délai en heures, éventuellement URL absolue du catalogue dans la langue de la commande grâce à `default_uri`).
- Pour ne pas dupliquer la construction des lignes, extraire un petit service commun (`App\Service\Order\OrderEmailContextFactory` : lignes et total formatés dans une langue), utilisé par `OrderConfirmationMailer` et `OrderCancellationMailer`. Le comportement de l'email de confirmation ne change pas (tests existants en non-régression).
- Message clair : commande annulée faute de paiement dans le délai, **aucun montant débité**, possibilité de repasser commande. Clés `email.cancellation.*` dans les 4 catalogues `messages+intl-icu.{fr,en,es,nl}.yaml` (paramètres ICU, pluriel pour les heures).
- **Seule l'annulation automatique envoie un email.** L'annulation par l'administrateur (`OrderTransitionHandler`) et l'« Abandon » du paiement factice (`PaymentProcessor::cancel()`) **restent sans email**, comportement inchangé. C'est pour cela que l'email est déclenché explicitement par `ExpiredOrderCanceller` et non par un écouteur générique `workflow.order_process.completed.cancel`.

### 7. Messenger et worker

- `config/packages/messenger.yaml` : **suppression du routage `sync` des emails en dev** (`when@dev`) : en dev comme en préproduction, `SendEmailMessage` part dans `async` et c'est le worker qui l'envoie à Mailpit. **Le test reste en `sync`** (assertions de messagerie inchangées).
- `compose.yaml` (dev) : nouveau service `worker`, même image que `php` (même `build`, mêmes volumes et variables), commande `php bin/console messenger:consume async scheduler_default --time-limit=3600 --memory-limit=128M -vv`, `restart: unless-stopped`, dépend de `database` (sain) et de `php`. Le worker garde le conteneur compilé en mémoire : après une modification de code, `docker compose restart worker`.
- `compose.prod.yaml` : le service `worker` consomme `async scheduler_default` (au lieu de `async` seul). Un seul réplica.
- Ordre des transports `async scheduler_default` : les emails ont la priorité sur les déclenchements planifiés.

### 8. Données de démo

Réponse 1 : les fixtures ajoutent **une commande `pending_payment` déjà expirée** (créée il y a plus de 24 h, `createdAt` posé par la factory), annulée au premier passage du Scheduler, avec son email dans Mailpit. Les autres commandes `pending_payment` des fixtures vieillissent normalement et seront annulées 24 h (ou `ORDER_PAYMENT_TTL`) après le chargement.

### 9. Schéma : aucune migration

Confirmé : aucune colonne ni index nouveau. La requête filtre d'abord sur `status = 'pending_payment'`, servie par `idx_orders_status` ; les commandes en attente sont par construction peu nombreuses (au plus environ 24 h de commandes, puisqu'elles sont annulées ensuite), le filtre sur `created_at` et le tri portent donc sur très peu de lignes. Un index composite `(status, created_at)` ne serait justifié qu'avec un grand volume de commandes en attente ; il serait alors ajouté par une migration dédiée. Aucune date ni motif d'annulation n'est stocké (réponse 4).

## Invariants préservés

- Statut modifié uniquement par le workflow `order_process` (`apply('cancel')`), aucun `setStatus()`.
- Montants en centimes (`int`) ; formatage par `PriceFormatter` à l'affichage seulement.
- UUIDv7 dans les journaux et les URL, jamais d'identifiant séquentiel ; aucune donnée personnelle dans les journaux.
- Instantané `OrderItem` inchangé (l'email lit les lignes archivées, dans la langue de la commande).
- `PaymentGatewayInterface` inchangée : la garde d'expiration est indépendante de la passerelle.
- Emails envoyés après le commit, jamais pour une transaction annulée.

## Alternatives écartées

- **Garde dans `PaymentProcessor` seulement** : ne protégerait pas les autres appels de `pay` (futur webhook Stripe, code de test, factory) et dupliquerait le mécanisme de blocage traduit.
- **Garde dans le voter seulement** : le voter est évalué sans verrou ; à la seconde près, un paiement pourrait passer après l'échéance.
- **Annulation au moment de la tentative de paiement (« paresseuse »)** : second chemin d'annulation, avec ou sans email selon le cas, plus difficile à tester ; le délai supplémentaire (au plus 15 min) est sans conséquence puisque le paiement est déjà refusé.
- **Écouteur `completed.cancel` qui envoie l'email selon le contexte `reason`** : couplage implicite ; un oubli de contexte ailleurs enverrait ou omettrait un email. L'appel explicite par le service est plus lisible.
- **Une transaction pour tout le lot** : verrous longs sur des commandes qu'un client essaie de payer, et une seule erreur annule tout le passage.
- **Message Messenger dédié (`CancelExpiredOrdersMessage` + gestionnaire)** au lieu de `RunCommandMessage` : second point d'entrée à maintenir pour le même traitement ; la commande reste utilisable à la main (exploitation, démonstration).
- **Expression cron (`*/15 * * * *`)** : exige `dragonmantank/cron-expression` ; l'alignement sur le quart d'heure n'apporte rien ici.
- **Scheduler `stateful` / `lock` dès maintenant** : inutiles avec un traitement idempotent et un seul worker (§5).
- **`updatedAt` comme référence** : modifiée par chaque transition, elle repousserait l'échéance.
- **Comparaison `NOW()` en SQL** : dépend du fuseau de MariaDB et n'est pas testable avec `MockClock`.
- **Colonne `expires_at`** : redondante avec `createdAt + TTL` et figerait un TTL qui peut changer ; migration inutile.
- **`Order` qui lit l'horloge dans son constructeur** : couple l'entité au composant Clock ; les tests n'en ont pas besoin (factory, `mockTime()`).
- **Cron système dans le conteneur** : processus supplémentaire hors de Symfony, non testable, alors que l'utilisateur a choisi Scheduler.

## Conséquences

- Deux dépendances (`symfony/scheduler`, `symfony/clock`), donc `composer.json` / `composer.lock` modifiés ; aucune migration. Nouvelle variable d'environnement `ORDER_PAYMENT_TTL` (`.env`, à documenter pour la préproduction).
- En dev, **les emails n'arrivent plus dans Mailpit sans le worker** (confirmation comprise) : le service `worker` démarre avec la stack ; `docker compose logs -f worker` pour suivre ; redémarrer le worker après une modification de code.
- Les données de démo vieillissent : les commandes `pending_payment` des fixtures seront annulées automatiquement 24 h après le chargement, avec un email par commande dans Mailpit (dev et démonstration en préproduction) ; la commande déjà expirée des fixtures l'est au premier passage (§8).
- Le statut affiché reste « En attente de paiement » jusqu'au passage suivant de la tâche (au plus 15 min après l'échéance), mais le paiement est déjà impossible.
- Avec Stripe (plus tard) : la session de paiement côté passerelle devra expirer **avant** l'échéance de la commande ; sinon un client pourrait être débité pour une commande que la garde `pay` refuse, ce qui imposerait un remboursement automatique. À traiter dans l'ADR Stripe.
- CI : rien à démarrer (les tests appellent le service et la commande directement, le planning est testé comme un objet) ; les nouvelles clés de traduction passent par `lint:translations`, le script de vérification et le test de parité ; `docker compose config --quiet` peut être ajouté pour `compose.yaml`.
- Documentation à mettre à jour : `docs/devops/docker-setup.md` (service `worker` en dev, emails asynchrones, redémarrage), `docs/devops/vps-preprod.md` (worker sur `async scheduler_default`, un seul réplica, `debug:scheduler`, `app:orders:cancel-expired --dry-run`), `docs/architecture/overview.md` (Scheduler, flux d'expiration, garde `pay`), `docs/architecture/database-schema.md` (aucune modification ; préciser que `idx_orders_status` sert la requête d'expiration).

## Réponses de l'utilisateur (2026-12-11)

Questions closes :

1. **Données de démo** : les fixtures ajoutent une commande `pending_payment` déjà expirée (plus de 24 h), annulée au premier passage du Scheduler (§8).
2. **Page de commande** : affichage de l'échéance « à payer avant le … » et d'une mention « délai dépassé » si la commande est expirée, au format de date actuel en attendant R6 (§2).
3. **Annulation par l'administrateur et « Abandon »** : restent sans email (comportement actuel, §6).
4. **Traçabilité** : ni date ni motif d'annulation stockés, aucune migration (§9).
5. **TTL** : réglable par `ORDER_PAYMENT_TTL` (défaut `PT24H` dans `.env`), `app.order_payment_ttl: '%env(ORDER_PAYMENT_TTL)%'`, validé par `OrderPaymentDeadline` (§1).
6. **Stripe** : l'alignement de l'expiration de la session de paiement sur l'échéance de la commande sera traité dans l'ADR Stripe.
