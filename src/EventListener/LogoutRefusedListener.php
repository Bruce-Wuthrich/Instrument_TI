<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\LogoutException;

/**
 * Déconnexion refusée (jeton CSRF invalide) : retour à l'accueil avec un message, plutôt qu'une page 403 brute.
 */
final class LogoutRefusedListener
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RequestStack $requestStack,
    ) {
    }

    #[AsEventListener(priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        for ($e = $throwable; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof LogoutException) {
                $session = $this->requestStack->getSession();
                if ($session instanceof FlashBagAwareSessionInterface) {
                    $session->getFlashBag()->add('error', 'La déconnexion a été refusée (jeton de sécurité invalide). Réessayez.');
                }
                $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_home')));

                return;
            }
        }
    }
}
