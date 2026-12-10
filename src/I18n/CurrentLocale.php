<?php

declare(strict_types=1);

namespace App\I18n;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Langue de la requête courante (`_locale`, fixée côté serveur par le chemin ou la route), bornée à `Locales::SUPPORTED`,
 * `fr` en repli (hors requête, ou langue inconnue). Aucune valeur venant du client (paramètre, prop Live, session) n'est lue ici.
 */
final class CurrentLocale
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function get(): string
    {
        return Locales::normalize($this->requestStack->getCurrentRequest()?->getLocale());
    }
}
