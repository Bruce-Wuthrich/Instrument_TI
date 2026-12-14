
## Complément (2026-12-14 04:20) : pagination de la liste des remboursements

- `StripePhpApi::listRefunds()` lit maintenant **toutes** les pages (`has_more` / `starting_after`, 100 par page) au lieu de la première seule. Un identifiant déjà lu est ignoré. Une page sans nouvel élément alors que `has_more` est vrai déclenche `refund_list_inconsistent`, et plus de 100 pages `refund_list_too_long` (les deux transitoires : réessayées au passage suivant, jamais de liste tronquée en silence ni de boucle infinie).
- Tests HTTP (`StripePhpApiHttpTest`) : succès répartis sur 3 pages (250 remboursements) ; `pending` ou `requires_action` sur une page suivante ; `requires_action` en page 3 prioritaire sur `pending` en page 2 ; contrôle avant création sur 2 pages ; doublons d'une page à l'autre comptés une fois ; page répétée ou vide avec `has_more` ; plafond de pages.
- Vérification : tests Stripe ciblés OK (149 tests, 521 assertions) ; PHPStan 0 ; CS-Fixer appliqué (mise en forme) ; lint:container, lint:twig, lint:yaml OK. Revue statique finale : **PASS**. Suite complète finale : **1427 tests, 9757 assertions, 0 échec**.
