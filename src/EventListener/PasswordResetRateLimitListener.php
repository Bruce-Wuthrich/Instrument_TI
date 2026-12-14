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
 * Limite par IP le parcours « mot de passe oublié » (ADR 0008, §6) : POST de la demande, POST et GET de la réinitialisation.
 * Le limiteur par adresse email est appliqué plus tard, par `PasswordResetRequester`, une fois le formulaire validé.
 */
final class PasswordResetRateLimitListener
{
    public function __construct(
        #[Autowire(service: 'limiter.password_reset_ip')]
        private readonly RateLimiterFactoryInterface $requestLimiter,
        #[Autowire(service: 'limiter.password_reset_submit')]
        private readonly RateLimiterFactoryInterface $submitLimiter,
        #[Autowire(service: 'limiter.password_reset_link')]
        private readonly RateLimiterFactoryInterface $linkLimiter,
        private readonly Environment $twig,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 8)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $request->attributes->get('_route');
        $factory = match (true) {
            $request->isMethod('POST') && 'app_forgot_password_request' === $route => $this->requestLimiter,
            $request->isMethod('POST') && 'app_reset_password' === $route => $this->submitLimiter,
            // Le GET du lien déclenche validation du jeton et ramasse-miettes : limité aussi (compteur distinct).
            $request->isMethod('GET') && 'app_reset_password' === $route => $this->linkLimiter,
            default => null,
        };
        if (null === $factory) {
            return;
        }

        $limit = $factory->create($request->getClientIp() ?? 'inconnue')->consume();
        if ($limit->isAccepted()) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('rate_limit/too_many_requests.html.twig'),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Cache-Control' => 'no-store, private'],
        ));
    }
}
