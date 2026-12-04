# Commande et workflow `order_process` (étape 9)

- **Date** : 2026-12-04 15:05
- **Branche** : feature_11_order_process

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | orchestration, questions à l'utilisateur, rédaction de la fiche, mise à jour de la mémoire et du plan |
| architecte | opus | ADR 0005 (marking store dédié, place `cart` transitoire, `OrderPlacer`, gardes, voter, tests attendus), §5 du schéma ; 4 questions posées à l'utilisateur |
| dev-symfony | sonnet | workflow, marking store, gardes, passage en caisse, voter, gabarits, « Mes commandes » — OK |
| testeur | sonnet | 85 nouveaux tests ; correction des fixtures de commandes (plus aucune en `cart`) ; aucun bug de production |
| verificateur | haiku | lint conteneur / Twig / YAML OK, mapping Doctrine valide, `workflow:dump` conforme, 193 tests / 1086 assertions, 0 ignoré — verdict OK |

**Échecs et reprises** : aucun. `dev-symfony` a signalé une anomalie préexistante (`OrderFactory` créait des commandes en `cart`, contraire à l'invariant de l'ADR 0005), corrigée par `testeur`.

## Fichier(s) modifié(s)

- `docs/architecture/decisions/0005-workflow-order-process-et-passage-en-caisse.md` — créé
- `docs/architecture/database-schema.md` — modifié
- `config/packages/workflow.yaml` — modifié
- `config/services.yaml` — modifié
- `config/packages/security.yaml` — modifié
- `src/Workflow/OrderStatusMarkingStore.php` — créé
- `src/Workflow/OrderGuardSubscriber.php` — créé
- `src/Service/CartService.php` — modifié
- `src/Service/Checkout/OrderPlacer.php` — créé
- `src/Service/Checkout/CheckoutSession.php` — créé
- `src/Service/Checkout/EmptyCartException.php` — créé
- `src/Service/Checkout/CartChangedException.php` — créé
- `src/Dto/Checkout/AddressData.php` — créé
- `src/Dto/Checkout/CheckoutData.php` — créé
- `src/Form/CheckoutType.php` — créé
- `src/Form/PostalAddressType.php` — créé
- `src/Controller/CheckoutController.php` — créé
- `src/Controller/AccountController.php` — modifié
- `src/Repository/OrderRepository.php` — modifié
- `src/Security/Voter/OrderVoter.php` — créé
- `src/Twig/CountryExtension.php` — créé
- `src/Factory/OrderFactory.php` — modifié
- `src/Story/AppStory.php` — modifié
- `templates/checkout/index.html.twig` — créé
- `templates/order/show.html.twig` — créé
- `templates/components/CartLiveComponent.html.twig` — modifié
- `templates/account/index.html.twig` — modifié
- `tests/Support/ActionLiveTrait.php` — créé
- `tests/Controller/CheckoutTest.php` — créé
- `tests/Controller/CartTest.php` — modifié
- `tests/Workflow/OrderStatusMarkingStoreTest.php` — créé
- `tests/Workflow/OrderWorkflowTest.php` — créé
- `tests/Service/Checkout/OrderPlacerTest.php` — créé
- `tests/Dto/AddressDataTest.php` — créé
- `tests/Service/CartServiceTest.php` — modifié
- `tests/Entity/OrderTest.php` — modifié
- `tests/Story/DonneesDeDemoTest.php` — modifié
- `PLAN.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-04_15-05_Commande-workflow-etape-9.md` — créé

## Résumé des changements

- **Workflow** : `state_machine` `order_process`, avec les places tirées de l'enum `OrderStatus`.
  - Transitions : `checkout` (cart → pending_payment), `pay`, `cancel` (cart|pending_payment), `ship`, `refund` (paid|shipped).
  - Pas de transition `fail` : un échec de paiement laisse la commande en `pending_payment`.
  - `audit_trail` activé.
- **Marking store dédié** `OrderStatusMarkingStore` : il écrit la propriété privée `status` par réflexion. Le marking store standard aurait exigé un `setStatus()` public, interdit.
- **Gardes** :
  - `checkout` : au moins une ligne et un total > 0 ;
  - `pay` : produit existant, publié, en stock suffisant ;
  - événement `entered` → `touch()`.
  - Le décrément du stock et l'email (`completed.pay`) sont repoussés à l'étape 10.
- **`OrderPlacer`** :
  - revalide le panier, avec une empreinte `CartService::fingerprint()` ;
  - crée la commande dans une transaction : snapshot des `OrderItem`, copie des adresses, transition `checkout` ;
  - vide le panier après le commit ;
  - absorbe la double soumission via `CheckoutSession` ;
  - ne laisse jamais de commande en `cart` en base.
- **Routes** :
  - `/commande` : formulaire d'adresses (CSRF), réservé à `ROLE_USER` ;
  - `/commande/{uuid}` : récapitulatif protégé par `OrderVoter`, avec un 404 pour un autre client.
  - Le bouton « Payer » est désactivé jusqu'à l'étape 10, et le lien « Commander » est actif dans le panier.
- **« Mes commandes »** apparaît dans `/compte`.
- **Décisions de l'utilisateur appliquées** :
  - livraison limitée à l'UE + CH + GB (`app.shipping_countries`, refus côté serveur), facturation tous pays ;
  - pas de réservation de stock ;
  - `app.order_payment_ttl` = 24 h déclaré, mais la tâche d'expiration n'est pas écrite ;
  - pas d'annulation par le client.
- **Fixtures** : `OrderFactory` passe par le workflow. La démo contient 3 commandes `pending_payment`, 1 `paid`, 1 `shipped` et 1 `cancelled`.

## Raison

Étape 9 du `PLAN.md`, conformément à CLAUDE.md §4.3 : statut modifié uniquement par des transitions, snapshot des lignes de commande, transaction ACID.

## Vérification

Verdict de `verificateur` : OK. 193 tests et 1086 assertions, aucun ignoré. `workflow:dump order_process` est conforme. `/commande` en anonyme renvoie un 302 vers `/connexion`.

## Mémoire

`.claude/MEMORY.md` :
- « Point de reprise » : étape 9 faite, prochaine étape 10 ;
- « Décisions » : réponses de l'utilisateur et ligne de l'`architecte` ;
- « À faire » : tâche d'expiration ;
- « Points ouverts » : pays de livraison retirés.

## Message de commit proposé

```
feat: commande et workflow order_process (passage en caisse, gardes, marking store dédié, Mes commandes)
```
