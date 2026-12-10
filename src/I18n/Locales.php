<?php

declare(strict_types=1);

namespace App\I18n;

/**
 * Source unique des langues du site (ADR 0006).
 * Doit rester cohérente avec `framework.enabled_locales`, `app.locale_requirement` et les préfixes de `config/routes.yaml`.
 */
final class Locales
{
    public const string DEFAULT = 'fr';

    /** Langues du site, français compris. */
    public const array SUPPORTED = ['fr', 'en', 'es', 'nl'];

    /** Langues traduites (hors langue de référence). */
    public const array TRANSLATED = ['en', 'es', 'nl'];

    /** Libellés français, pour le back-office. */
    public const array BACK_OFFICE_LABELS = [
        'fr' => 'Français',
        'en' => 'Anglais',
        'es' => 'Espagnol',
        'nl' => 'Néerlandais',
    ];

    /** Ramène une valeur quelconque à une langue prise en charge ; `fr` si elle est absente ou inconnue. */
    public static function normalize(?string $locale): string
    {
        return null !== $locale && \in_array($locale, self::SUPPORTED, true) ? $locale : self::DEFAULT;
    }

    private function __construct()
    {
    }
}
