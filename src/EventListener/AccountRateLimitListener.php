<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\Account\PasswordAttemptGuard;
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
 * Limite les POST de modification du compte (profil, mot de passe) : une fenêtre par utilisateur ET par page.
 * Toutes les soumissions comptent, valides ou non (le mot de passe actuel est testable). Un second compteur (`PasswordAttemptGuard`, échecs du mot de passe actuel sur 24 h) bloque aussi les deux pages. Réponse 429 sans effet de bord.
 */
final class AccountRateLimitListener
{
    private const array PAGES = [
        'app_account_profile' => 'profile',
        'app_account_password' => 'password',
    ];

    public function __construct(
        #[Autowire(service: 'limiter.account_update')]
        private readonly RateLimiterFactoryInterface $limiter,
        private readonly PasswordAttemptGuard $guard,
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

        $route = $request->attributes->get('_route');
        $page = \is_string($route) ? (self::PAGES[$route] ?? null) : null;
        $user = $this->tokenStorage->getToken()?->getUser();
        // Anonyme : le contrôle d'accès redirigera vers la connexion, rien à limiter ici.
        if (null === $page || !$user instanceof User) {
            return;
        }

        // Compteur d'échecs du mot de passe actuel épuisé : refus sans rien évaluer ni consommer.
        $limit = $this->guard->status($user);
        if (0 !== $limit->getRemainingTokens()) {
            $limit = $this->limiter->create($page.':'.$user->getId()->toRfc4122())->consume();
            if ($limit->isAccepted()) {
                return;
            }
        }

        $event->setResponse(new Response(
            $this->twig->render('rate_limit/too_many_requests.html.twig'),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
        ));
    }
}
