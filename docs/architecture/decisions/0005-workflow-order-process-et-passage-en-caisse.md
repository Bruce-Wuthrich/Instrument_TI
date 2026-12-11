# ADR 0005 — Workflow `order_process` et passage en caisse

- **Statut** : accepté (choix techniques) ; questions produit listées en fin de document, à confirmer par l'utilisateur
- **Date** : 2026-12-04
- **Auteur** : agent `architecte`

## Contexte

CLAUDE.md §4.3 impose une `state_machine` `order_process` adossée à la `BackedEnum` `App\Enum\OrderStatus` (places `cart`, `pending_payment`, `paid`, `shipped`, `cancelled`, `refunded`) et interdit tout `$order->setStatus(...)`. L'ADR 0002 a conçu `Order` **sans setter de statut** (propriété privée `status` typée `OrderStatus`, valeur initiale `Cart`). Le panier vit en session (`CartService`, étape 8, CLAUDE.md §4.2) et n'est jamais persisté. La décrémentation du stock et l'email de confirmation sont déclenchés par `workflow.order_process.completed.pay` (étape 10).

Vérification du code de `symfony/workflow` v7.4.24 installé (`MethodMarkingStore`) : le marking store `method` gère bien les `BackedEnum` (lecture : `->value` ; écriture : `Enum::from()` selon le type déclaré), **mais il exige une méthode publique `set<Property>()` ou une propriété publique**. Une propriété privée, ou `public private(set)` (écrite hors de la portée de la classe), lève une `LogicException` à la première transition. `marking_store: { type: method, property: status }` imposerait donc un `setStatus()` public, ce que CLAUDE.md et l'ADR 0002 interdisent.

## Décision

1. **Marking store dédié** `App\Workflow\OrderStatusMarkingStore` (implémente `MarkingStoreInterface`), déclaré par `marking_store: { service: App\Workflow\OrderStatusMarkingStore }`. Il lit `Order::getStatus()->value` et écrit la propriété privée `status` par réflexion (`ReflectionProperty::setValue`, comme l'hydratation Doctrine), après `OrderStatus::from()`. Il refuse tout sujet qui n'est pas un `Order`. Résultat : **aucune méthode publique ne modifie le statut** ; seul le workflow le fait.
2. **Places issues de l'enum** : `places: 'App\Enum\OrderStatus::*'` (glob FQCN géré par FrameworkBundle 7.4), `initial_marking`, `from` et `to` en `!php/enum App\Enum\OrderStatus::…`. L'enum reste la source unique des noms de places.
3. **Transitions** :

   | Transition | De | Vers | Déclencheur |
   |------------|----|------|-------------|
   | `checkout` | `cart` | `pending_payment` | `OrderPlacer` (étape 9) |
   | `pay` | `pending_payment` | `paid` | passerelle de paiement (étape 10) |
   | `cancel` | `cart`, `pending_payment` | `cancelled` | abandon du paiement (étape 10), expiration (plus tard) |
   | `ship` | `paid` | `shipped` | back-office (étape 11) |
   | `refund` | `paid`, `shipped` | `refunded` | back-office (étape 11) |

   **Pas de transition `fail`** : un échec de paiement n'est pas un changement d'état (CLAUDE.md §4.4 : retour au checkout avec un message flash) ; la commande reste en `pending_payment` et peut être payée à nouveau. **Pas de `cancel` depuis `paid`** : après encaissement, c'est un remboursement (`refund`).
4. **La place `cart` est transitoire et jamais persistée.** `OrderPlacer` construit l'`Order` (statut `cart`, valeur du constructeur), copie les lignes (`OrderItem::snapshotOf`), applique `checkout` puis flushe, le tout dans une seule transaction. Invariant : **aucune ligne `orders` en statut `cart`**. Cela respecte les places imposées par CLAUDE.md, fait passer la création par une vraie transition (gardes et événements) et ne duplique pas le panier de session en base.
5. **Pas de réservation de stock au passage en caisse.** Le stock n'est modifié qu'au `completed.pay` (CLAUDE.md §4.3). Contrôles :
   - au checkout : revalidation du panier par `CartService::getItems()` (publication, stock, quantités) et **empreinte du panier** (`CartService::fingerprint()`, hachage des triplets UUID / quantité / prix en centimes) postée avec le formulaire ; si elle diffère ou si le panier a été corrigé, le formulaire est réaffiché avec les messages, sans créer de commande ;
   - **garde sur `pay` dès l'étape 9** (`App\Workflow\OrderGuardSubscriber`) : chaque ligne doit référencer un produit existant, publié, avec un stock ≥ quantité ; sinon `TransitionBlocker` avec un message en français ;
   - à l'étape 10, le gestionnaire de paiement verrouille la commande et les produits (`PESSIMISTIC_WRITE`, par ordre d'UUID) dans une transaction avant `can('pay')` / `apply('pay')`, pour que deux paiements concurrents du dernier exemplaire ne passent pas tous les deux la garde.
6. **Garde sur `checkout`** : au moins une ligne et un total strictement positif. **Listener `entered`** (`workflow.order_process.entered`) : `Order::touch()`. `audit_trail` activé (journalisation des transitions).
7. **Double soumission** : la session PHP native (gestionnaire par fichiers) sérialise les requêtes d'une même session ; le panier est vidé **après** le commit ; la dernière empreinte et l'UUID de la commande créée sont gardés en session (`checkout.last`). Une seconde soumission avec la même empreinte et un panier vide redirige vers la commande déjà créée au lieu d'afficher une erreur.
8. **Aucune migration** : le schéma de l'étape 4 (colonne `orders.status` `VARCHAR(20)`, index `idx_orders_status`) suffit.

## Alternatives écartées

- **`marking_store: { type: method, property: status }`** : nécessite un `setStatus()` public, interdit.
- **Méthode publique renommée (`setMarking()` marquée `@internal`)** : c'est toujours un setter public appelable partout, la règle ne serait garantie que par convention.
- **Propriété `public private(set) OrderStatus $status`** : l'écriture par `MethodMarkingStore` se fait hors de la portée de la classe et échoue.
- **Commande créée directement en `pending_payment` (sans place `cart`)** : contredit la liste des états de CLAUDE.md §4.3 et la création ne passerait par aucune transition.
- **Panier persisté en base comme `Order` en `cart`** : contredit CLAUDE.md §4.2 (panier en session, anonymes compris) et créerait des milliers de commandes fantômes.
- **Réservation (décrément) du stock au checkout** : contredit CLAUDE.md §4.3 (décrément au `completed.pay`) et oblige à restituer le stock à chaque abandon ou expiration. Reste possible si l'utilisateur la demande (voir questions).
- **Transition `fail` vers une place `payment_failed`** : place non prévue par CLAUDE.md, sans valeur métier (le client peut réessayer).
- **Gardes par expression (`guard: "is_granted('ROLE_ADMIN')"`)** sur `ship` / `refund` : dépendent d'un jeton de sécurité, donc inutilisables en console ou dans le Scheduler ; l'autorisation se fait au niveau des contrôleurs (back-office, étape 11).

## Conséquences

- `framework.workflows.order_process` ne contient pas de `type: method` ; tout futur sujet du workflow devra avoir son propre marking store.
- Le test « aucun `setStatus()` » de `OrderTest` reste valable ; on ajoute un test qui vérifie qu'aucune méthode publique d'`Order` ne modifie le statut et que les transitions passent par le service `state_machine.order_process`.
- Sans réservation, deux clients peuvent avoir chacun une commande en attente pour le dernier exemplaire ; le second paiement sera bloqué par la garde `pay` (message clair). Avec une vraie passerelle (Stripe), le cas « argent capturé puis stock épuisé » devra être traité par une annulation / un remboursement auprès de la passerelle.
- Les commandes `pending_payment` abandonnées s'accumulent tant qu'aucune expiration n'existe (proposée : commande console planifiée appliquant `cancel` avec le contexte `reason: expired`). Décidé par l'ADR 0007 (2026-12-11) : `app:orders:cancel-expired` planifiée par Scheduler, garde `pay` sur l'échéance.
- Questions produit encore ouvertes (pays de livraison, réservation, délai d'expiration, annulation par le client) : voir `.claude/MEMORY.md` et le plan de l'étape 9.
