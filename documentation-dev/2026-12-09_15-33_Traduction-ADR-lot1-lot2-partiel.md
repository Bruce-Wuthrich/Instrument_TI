# Traduction : ADR 0006, lot 1 (routage localisé), lot 2 interrompu

- **Date** : 2026-12-09 15:33
- **Branche** : feature_15_translate

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | questionnaires de décision, orchestration, MEMORY.md, rédaction de la fiche |
| architecte | opus | ADR 0006 proposé, puis révisé selon les réponses de l'utilisateur (chemins et slugs traduits, onglets fixes) et accepté |
| dev-symfony | sonnet | lot 1 : routage localisé fr/en/es/nl, racine selon Accept-Language, sélecteur de langue, access_control par route, tests passés en /fr — OK (569 tests, lints, PHPStan, CS-Fixer) |
| dev-symfony | sonnet | lot 2 (extraction des textes en fr) — **interrompu** à la demande de l'utilisateur, travail partiel non vérifié |

**Échecs et reprises** : lot 2 arrêté en cours de route (fin de journée de l'utilisateur) ; il reste à le reprendre et le terminer.

## Fichier(s) modifié(s)

- `assets/styles/app.css` — modifié
- `composer.json` — modifié
- `composer.lock` — modifié
- `config/packages/security.yaml` — modifié
- `config/packages/translation.yaml` — modifié
- `config/reference.php` — modifié
- `config/routes.yaml` — modifié
- `config/routes/ux_live_component.yaml` — modifié
- `config/services.yaml` — modifié
- `src/Controller/AccountController.php` — modifié
- `src/Controller/CartController.php` — modifié
- `src/Controller/CatalogueController.php` — modifié
- `src/Controller/CheckoutController.php` — modifié
- `src/Controller/FakePaymentController.php` — modifié
- `src/Controller/HomeController.php` — modifié
- `src/Controller/ProductController.php` — modifié
- `src/Controller/RegistrationController.php` — modifié
- `src/Controller/SecurityController.php` — modifié
- `src/Dto/CatalogueQuery.php` — modifié
- `src/Dto/Checkout/AddressData.php` — modifié
- `src/Dto/Checkout/CheckoutData.php` — modifié
- `src/Dto/RegistrationData.php` — modifié
- `src/Entity/Embeddable/PostalAddress.php` — modifié
- `src/Entity/Order.php` — modifié
- `src/Entity/OrderItem.php` — modifié
- `src/Entity/User.php` — modifié
- `src/Enum/OrderStatus.php` — modifié
- `src/Enum/ProductSort.php` — modifié
- `src/EventListener/LogoutRefusedListener.php` — modifié
- `src/Form/CheckoutType.php` — modifié
- `src/Form/PostalAddressType.php` — modifié
- `src/Form/RegistrationFormType.php` — modifié
- `src/Payment/FakePaymentGateway.php` — modifié
- `src/Payment/PaymentResult.php` — modifié
- `src/Service/CartService.php` — modifié
- `src/Service/Checkout/CartChangedException.php` — modifié
- `src/Service/Checkout/EmptyCartException.php` — modifié
- `src/Service/Checkout/OrderBlockedException.php` — modifié
- `src/Service/Checkout/OrderPlacer.php` — modifié
- `src/Service/Payment/OrderConfirmationMailer.php` — modifié
- `src/Service/Payment/PaymentProcessingResult.php` — modifié
- `src/Service/Payment/PaymentProcessor.php` — modifié
- `src/Service/PriceFormatter.php` — modifié
- `src/Service/UserRegistration.php` — modifié
- `src/Twig/Components/AddToCartButtonComponent.php` — modifié
- `src/Twig/Components/CartLiveComponent.php` — modifié
- `src/Twig/CountryExtension.php` — modifié
- `src/Twig/PriceExtension.php` — modifié
- `src/Workflow/OrderGuardSubscriber.php` — modifié
- `templates/_partials/product_card.html.twig` — modifié
- `templates/_partials/product_image.html.twig` — modifié
- `templates/account/index.html.twig` — modifié
- `templates/base.html.twig` — modifié
- `templates/cart/index.html.twig` — modifié
- `templates/catalogue/index.html.twig` — modifié
- `templates/checkout/index.html.twig` — modifié
- `templates/components/AddToCartButtonComponent.html.twig` — modifié
- `templates/components/CartCounterComponent.html.twig` — modifié
- `templates/components/CartLiveComponent.html.twig` — modifié
- `templates/email/order_confirmation.html.twig` — modifié
- `templates/home/index.html.twig` — modifié
- `templates/order/show.html.twig` — modifié
- `templates/payment/fake.html.twig` — modifié
- `templates/product/show.html.twig` — modifié
- `templates/rate_limit/too_many_requests.html.twig` — modifié
- `templates/security/login.html.twig` — modifié
- `templates/security/register.html.twig` — modifié
- `templates/security/too_many_registrations.html.twig` — modifié
- `tests/Admin/AdminAccessTest.php` — modifié
- `tests/Admin/DashboardTest.php` — modifié
- `tests/Controller/CartLiveLimitesTest.php` — modifié
- `tests/Controller/CartTest.php` — modifié
- `tests/Controller/CatalogueTest.php` — modifié
- `tests/Controller/CheckoutTest.php` — modifié
- `tests/Controller/FakePaymentLimitesTest.php` — modifié
- `tests/Controller/FakePaymentTest.php` — modifié
- `tests/Controller/LimitesPaiementTest.php` — modifié
- `tests/Controller/SecurityTest.php` — modifié
- `tests/Payment/FakePaymentGatewayTest.php` — modifié
- `tests/Payment/PaymentProcessorLimitesTest.php` — modifié
- `tests/Payment/PaymentProcessorTest.php` — modifié
- `tests/Service/CartServiceLimitesTest.php` — modifié
- `tests/Service/CartServiceTest.php` — modifié
- `tests/Service/Checkout/OrderPlacerLimitesTest.php` — modifié
- `tests/Service/Checkout/OrderPlacerTest.php` — modifié
- `tests/Service/OrderConfirmationMailerTest.php` — modifié
- `tests/Support/ActionLiveTrait.php` — modifié
- `tests/Workflow/OrderGuardSubscriberTest.php` — modifié
- `docs/architecture/decisions/0006-internationalisation.md` — créé
- `src/Controller/LocaleRootController.php` — créé
- `src/EventListener/LocaleFromPathListener.php` — créé
- `src/I18n/AlternateUrlGenerator.php` — créé
- `src/I18n/Locales.php` — créé
- `src/Twig/LocaleSwitchExtension.php` — créé
- `templates/bundles/TwigBundle/Exception/error.html.twig` — créé
- `templates/bundles/TwigBundle/Exception/error403.html.twig` — créé
- `templates/bundles/TwigBundle/Exception/error404.html.twig` — créé
- `tests/Controller/LocalisationTest.php` — créé
- `tests/I18n/LocalesTest.php` — créé
- `translations/messages+intl-icu.fr.yaml` — créé
- `translations/validators+intl-icu.fr.yaml` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- ADR 0006 « Internationalisation » accepté : fr (référence), en, es, nl ; préfixe et chemins traduits ; `/` en 302 selon Accept-Language ; anciennes URL en 404 ; catalogue traduit (`ProductTranslation`, `CategoryTranslation`, slug de catégorie traduit) ; back-office en français avec onglets fixes par langue ; `orders.locale`.
- Lot 1 terminé : 13 routes publiques en 4 langues, `LocaleRootController`, `LocaleFromPathListener`, `AlternateUrlGenerator` + `locale_switch_url()`, `access_control` par nom de route, Live sous `/{_locale}/_components`, `twig/intl-extra`, tests en `/fr/…` et nouveaux tests (`LocalesTest`, `LocalisationTest`).
- Lot 2 partiel : début d'extraction vers `translations/messages+intl-icu.fr.yaml` et `validators+intl-icu.fr.yaml` (templates, DTO, formulaires, services, enums, PriceFormatter…). État non vérifié.

## Raison

« Plus tard » de PLAN.md : traduction du site dans les langues choisies à l'étape 0.

## Vérification

Lot 1 : vérifié par dev-symfony (569 tests verts, lints, PHPStan 0, CS-Fixer 0). Lot 2 : **non vérifié** (interrompu) ; `verificateur` non passé — à faire à la fin de l'étape.

## Mémoire

`.claude/MEMORY.md` : section « Décisions » (internationalisation, ADR 0006) et « Point de reprise ».

## Message de commit proposé

```
wip: traduction — ADR 0006, routage localisé (lot 1) et extraction partielle des textes en fr (lot 2, non vérifié)
```
