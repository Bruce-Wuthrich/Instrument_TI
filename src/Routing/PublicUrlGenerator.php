<?php

declare(strict_types=1);

namespace App\Routing;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Génère des URL absolues fondées sur `DEFAULT_URI`, jamais sur l'en-tête `Host` de la requête en cours (ADR 0008, §5).
 * Le contexte du routeur est remplacé le temps de l'appel puis restauré, même en cas d'exception.
 */
final class PublicUrlGenerator
{
    public function __construct(
        private readonly RouterInterface $router,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $defaultUri,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function absolute(string $route, array $parameters = []): string
    {
        $previous = $this->router->getContext();
        $this->router->setContext(RequestContext::fromUri($this->defaultUri));
        try {
            return $this->router->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->router->setContext($previous);
        }
    }
}
