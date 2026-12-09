<?php

declare(strict_types=1);

namespace App\EventListener;

use App\I18n\Locales;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Applique la langue du premier segment du chemin (/en/…) avant le routeur, pour que les pages d'erreur
 * (404 sur /en/xyz) s'affichent dans la langue demandée même sans route trouvée.
 */
final class LocaleFromPathListener
{
    // Priorité 33 : juste avant le RouterListener (32).
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 33)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $segment = explode('/', ltrim($request->getPathInfo(), '/'), 2)[0];

        if (\in_array($segment, Locales::SUPPORTED, true)) {
            $request->setLocale($segment);
        }
    }
}
