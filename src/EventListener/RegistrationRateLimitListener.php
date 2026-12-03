<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Twig\Environment;

/**
 * Limite les soumissions de `POST /inscription` par IP (réponse 429 au-delà du plafond).
 */
final class RegistrationRateLimitListener
{
    public function __construct(
        #[Autowire(service: 'limiter.registration')]
        private readonly RateLimiterFactoryInterface $registrationLimiter,
        private readonly Environment $twig,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 8)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || 'app_register' !== $request->attributes->get('_route') || !$request->isMethod('POST')) {
            return;
        }

        $limit = $this->registrationLimiter->create($request->getClientIp() ?? 'inconnue')->consume();
        if ($limit->isAccepted()) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('security/too_many_registrations.html.twig'),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
        ));
    }
}
