<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Style de code : règles @Symfony (non risquées). Lancer :
//   docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff   (mesure)
//   docker compose exec php vendor/bin/php-cs-fixer fix                    (applique)
$finder = (new Finder())
    ->in([
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/migrations',
        __DIR__.'/config',
    ])
    ->name('*.php')
    // Fichiers gérés par Symfony Flex / générés (réécrits automatiquement) : non reformatés.
    ->notPath(['reference.php', 'bundles.php']);

return (new Config())
    // `declare_strict_types` est classée « risquée » par l'outil, mais déjà vraie partout ; @Symfony reste non risqué.
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'declare_strict_types' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        // Commentaires en français : on ne réécrit pas les résumés ni les commentaires de documentation.
        'phpdoc_summary' => false,
        'phpdoc_to_comment' => false,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__.'/var/.php-cs-fixer.cache');
