# Qualité, sécurité et documentation (étape 12)

- **Date** : 2026-12-08 14:14
- **Branche** : feature_13_test

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | décisions de l'utilisateur (outils de qualité, A1, A2) ; régénération d'`APP_SECRET` dans `.env.local` (A1, valeur jamais affichée) et `cache:clear` ; correction du `README.md` (données de démo) ; mise à jour de `MEMORY.md` et `PLAN.md` ; rédaction de la fiche |
| auditeur-securite | opus | audit complet, back-office en priorité : 0 critique, 1 élevée (A1), 1 moyenne (A2), 4 basses (A3 à A6), 6 informations (A7 à A12) ; aucun fichier modifié |
| testeur | sonnet | revue manuelle de la couverture et ajout de 66 tests de cas limites (417 → 483) ; aucun bug trouvé (en parallèle de l'audit) |
| redacteur-docs | haiku | `overview.md`, `docker-setup.md`, mise à jour de `database-schema.md` et liens dans le `README.md` (en parallèle de l'audit) |
| dev-symfony | sonnet | correctifs A2 à A9 avec 26 tests (483 → 509), PHPStan niveau 6 (0 erreur, sans baseline), PHP-CS-Fixer (18 fichiers reformatés) |
| verificateur | haiku | OK : 509 tests et 3023 assertions ; PHPStan 0 erreur ; CS-Fixer : 0 fichier à corriger ; lints et `schema:validate` OK ; `/` 200, `/admin` en anonyme 302 |

**Échecs et reprises** :
- A12 (marqueurs de conflit dans `MEMORY.md`) : constat périmé, le conflit avait été résolu le matin même ; aucune action.
- `testeur` a corrigé 7 échecs dus à ses propres tests, sans toucher au code de production.
- Un ancien `verificateur` a été relancé par l'utilisateur pendant l'enchaînement, sans incidence constatée.

## Fichier(s) modifié(s)

- `.env.local` — modifié (non versionné : `APP_SECRET` régénéré)
- `.claude/MEMORY.md` — modifié
- `.gitignore` — modifié
- `.php-cs-fixer.dist.php` — créé
- `phpstan.dist.neon` — créé
- `PLAN.md` — modifié
- `README.md` — modifié
- `composer.json` — modifié
- `composer.lock` — modifié
- `symfony.lock` — modifié
- `config/packages/monolog.yaml` — modifié
- `config/packages/vich_uploader.yaml` — modifié
- `config/preload.php` — modifié
- `config/services.yaml` — modifié
- `config/services_test.yaml` — créé
- `docs/architecture/overview.md` — créé
- `docs/devops/docker-setup.md` — créé
- `docs/architecture/database-schema.md` — modifié
- `src/Controller/Admin/CategoryCrudController.php` — modifié
- `src/Controller/Admin/OrderTransitionController.php` — modifié
- `src/Controller/Admin/ProductCrudController.php` — modifié
- `src/Controller/Admin/UserCrudController.php` — modifié
- `src/Controller/ProductController.php` — modifié
- `src/Controller/RegistrationController.php` — modifié
- `src/Controller/SecurityController.php` — modifié
- `src/DataFixtures/AppFixtures.php` — modifié
- `src/Entity/Category.php` — modifié
- `src/Entity/OrderItem.php` — modifié
- `src/Entity/Product.php` — modifié
- `src/Entity/ProductImage.php` — modifié
- `src/Factory/OrderFactory.php` — modifié
- `src/Factory/OrderItemFactory.php` — modifié
- `src/Factory/ProductFactory.php` — modifié
- `src/Form/Admin/ProductImageType.php` — modifié
- `src/Form/CheckoutType.php` — modifié
- `src/Form/PostalAddressType.php` — modifié
- `src/Form/RegistrationFormType.php` — modifié
- `src/Repository/ProductRepository.php` — modifié
- `src/Repository/UserRepository.php` — modifié
- `src/Security/Voter/OrderVoter.php` — modifié
- `src/Service/Admin/AdminAuditLogger.php` — créé
- `src/Service/Admin/OrderTransitionHandler.php` — modifié
- `src/Service/Checkout/OrderImageArchiver.php` — créé
- `src/Service/Checkout/OrderPlacer.php` — modifié
- `src/Twig/Components/CartLiveComponent.php` — modifié
- `templates/admin/order/_items.html.twig` — modifié
- `tests/bootstrap.php` — modifié
- `tests/object-manager.php` — créé
- `tests/Admin/AbstractAdminTestCase.php` — modifié
- `tests/Admin/CategoryCrudTest.php` — modifié
- `tests/Admin/DurcissementAdminTest.php` — créé
- `tests/Admin/OrderCrudTest.php` — modifié
- `tests/Admin/ProductCrudTest.php` — modifié
- `tests/Admin/ProductImageTypeTest.php` — modifié
- `tests/Controller/CartLiveLimitesTest.php` — créé
- `tests/Controller/CartTest.php` — modifié
- `tests/Controller/CheckoutTest.php` — modifié
- `tests/Controller/FakePaymentLimitesTest.php` — créé
- `tests/Controller/FakePaymentTest.php` — modifié
- `tests/Controller/SecurityTest.php` — modifié
- `tests/Entity/BornesTest.php` — créé
- `tests/Entity/OrderItemTest.php` — modifié
- `tests/EventSubscriber/OrderPaidSubscriberTest.php` — créé
- `tests/Payment/PaymentProcessorLimitesTest.php` — créé
- `tests/Service/CartServiceLimitesTest.php` — créé
- `tests/Service/CartServiceTest.php` — modifié
- `tests/Service/Checkout/CheckoutSessionTest.php` — créé
- `tests/Service/Checkout/OrderImageArchiverTest.php` — créé
- `tests/Service/Checkout/OrderPlacerLimitesTest.php` — créé
- `tests/Service/Checkout/OrderPlacerTest.php` — modifié
- `tests/Service/OrderConfirmationMailerTest.php` — créé
- `tests/Validator/CategoryDepthValidatorTest.php` — modifié
- `tests/Workflow/OrderGuardSubscriberTest.php` — créé
- `tests/Workflow/OrderStatusMarkingStoreTest.php` — modifié
- `tests/Workflow/OrderWorkflowTest.php` — modifié
- `documentation-dev/2026-12-08_14-14_Qualite-securite-documentation-etape-12.md` — créé

## Résumé des changements

### Audit de sécurité

| Point | Gravité | Correctif |
|-------|---------|-----------|
| A1 | élevée | L'`APP_SECRET` actif était la valeur compromise de l'historique Git (`c855a1a`), alors que la mémoire le disait régénéré. Il a été régénéré. |
| A2 | moyenne | L'image principale est copiée dans `public/uploads/orders/` au moment de la commande (`OrderImageArchiver`, dans la transaction, avec nettoyage en cas d'échec). Un produit déjà vendu ne peut plus être supprimé. |
| A3 | basse | Plus aucune donnée saisie n'est interpolée dans les flashes du back-office (EasyAdmin les affiche en `|raw`). |
| A4 | basse | Les images sont limitées à 6000 × 6000 px, avec `detectCorrupted`. |
| A5 | basse | Journal d'audit dans le canal `admin` (`var/log/admin_<env>.log`) : changements de rôles, transitions de commande, suppressions. |
| A6 | basse | Bornes ajoutées : stock ≤ 1 000 000, positions ≤ 32767. |
| A7 | info | `ajaxEdit` répond 409 en cas de conflit de version. |
| A8 | info | `Requirement::UUID_V7` sur la route des transitions et sur `ProductController`. |
| A9 | info | Il reste toujours au moins un `ROLE_ADMIN` (verrou `SELECT … FOR UPDATE`). |
| A10, A11 | info | Reportés (Stripe ; préproduction). |
| A12 | — | Constat périmé, rien à faire. |

### Tests

- 255 tests à l'étape 10, 417 après l'étape 11, puis 509 à la fin de cette étape : +66 cas limites (panier, Live Components, commande, workflow, paiement, subscriber, mailer) et +26 tests pour les correctifs d'audit.
- `OrderFactory` ne laisse plus d'email parasite en file d'attente.

### Outils

- PHPStan niveau 6, avec les extensions Symfony, Doctrine et PHPUnit : 0 erreur, sans baseline.
  - Sur 58 erreurs initiales, 8 à 9 étaient de vrais problèmes, corrigés. Exemple : l'import d'un `MapEntity` inexistant, donc ignoré à l'exécution.
  - Les réglages restants sont justifiés dans le `.neon`.
- PHP-CS-Fixer, règles `@Symfony`, `declare_strict_types` et ordre des imports : 18 fichiers reformatés.

### Documentation

- `docs/architecture/overview.md`, avec des diagrammes Mermaid (parcours client, workflow).
- `docs/devops/docker-setup.md`.
- `database-schema.md` mis à jour (`product.version`).
- `README.md` : liens vers la documentation et données de démo corrigées.

## Raison

Étape 12 de `PLAN.md` : couvrir les parties critiques par des tests, réaliser l'audit de sécurité complet avant la préproduction (le back-office n'avait jamais été audité) et produire la documentation de référence. L'utilisateur a choisi d'ajouter PHPStan et PHP-CS-Fixer, sans mesure de couverture.

## Vérification

`verificateur` : **OK**.
- 509 tests et 3023 assertions passent.
- PHPStan : 0 erreur. PHP-CS-Fixer : 0 fichier à corriger sur 141.
- `lint:container`, `lint:twig` (22 fichiers) et `lint:yaml` (35 fichiers) sont OK, ainsi que `doctrine:schema:validate`.
- `GET /` répond 200 ; `GET /admin` en anonyme renvoie un 302 vers `/connexion`.

La base de dev a été rechargée par les fixtures : les commandes de démo ont désormais leurs copies d'images.

## Mémoire

`.claude/MEMORY.md` :
- **Point de reprise** mis à jour.
- **Décisions** : outils de qualité ; images des commandes (A2).
- **À faire** : APP_SECRET coché ; docs cochées ; nouveaux points ajoutés (ADR A2, A10/A11, nettoyage de `var/test-uploads/`, PHPStan et CS-Fixer dans la CI).

## Message de commit proposé

Les correctifs, le typage et le reformatage touchent souvent les mêmes fichiers. Un seul commit est donc le plus simple :

```
feat: étape 12 — correctifs d'audit (images de commande archivées, produit vendu non supprimable, journal admin, dernier admin, bornes), tests des cas limites, PHPStan niveau 6, PHP-CS-Fixer et documentation
```
