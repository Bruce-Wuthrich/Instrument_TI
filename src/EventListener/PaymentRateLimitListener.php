<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Environment;

/**
 * Limite les POST sensibles : validation de la commande (`app_checkout`) et issue du paiement factice
 * (`app_fake_payment_issue`) et démarrage du paiement (`app_order_pay`). Clé = utilisateur connecté, adresse IP en repli ; réponse 429 sans effet de bord.
 */
final class PaymentRateLimitListener
{
    public function __construct(
        #[Autowire(service: 'limiter.checkout_order')]
        private readonly RateLimiterFactoryInterface $checkoutLimiter,
        #[Autowire(service: 'limiter.fake_payment')]
        private readonly RateLimiterFactoryInterface $paymentLimiter,
        #[Autowire(service: 'limiter.payment_start')]
        private readonly RateLimiterFactoryInterface $paymentStartLimiter,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
    ) {
    }

    // Priorité 7 : après le pare-feu (8), pour connaître l'utilisateur connecté.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod(Request::METHOD_POST)) {
            return;
        }

        $factory = match ($request->attributes->get('_route')) {
            'app_checkout' => $this->checkoutLimiter,
            'app_fake_payment_issue' => $this->paymentLimiter,
            'app_order_pay' => $this->paymentStartLimiter,
            default => null,
        };
        if (null === $factory) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        $key = $user instanceof User ? 'user_'.$user->getId()->toRfc4122() : 'ip_'.($request->getClientIp() ?? 'inconnue');

        $limit = $factory->create($key)->consume();
        if ($limit->isAccepted()) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('rate_limit/too_many_requests.html.twig'),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
        ));
    }
}
