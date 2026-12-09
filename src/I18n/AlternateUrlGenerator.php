<?php

declare(strict_types=1);

namespace App\I18n;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * URL de la page courante dans une autre langue (sélecteur de langue et liens hreflang).
 *
 * Utilise le nom de route canonique (`_route`) et ses paramètres ; l'attribut de requête
 * `_alternate_route_params` (`locale => [paramètre => valeur]`) permet à un contrôleur de fournir
 * des paramètres propres à chaque langue (slug de catégorie traduit, lot 4). Sans route nommée,
 * ou pour une route qui n'existe pas dans la langue cible (erreur, back-office, POST seul),
 * on renvoie l'accueil de la langue.
 */
final class AlternateUrlGenerator
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly RouterInterface $router,
    ) {
    }

    public function generate(string $locale): string
    {
        if (!\in_array($locale, Locales::SUPPORTED, true)) {
            throw new \InvalidArgumentException(sprintf('Langue non prise en charge : %s.', $locale));
        }

        $request = $this->requestStack->getMainRequest();
        $route = $request?->attributes->get('_route');

        if (null === $request || !\is_string($route) || !$this->isSwitchable($route, $locale)) {
            return $this->router->generate('app_home', ['_locale' => $locale]);
        }

        /** @var array<string, mixed> $routeParams */
        $routeParams = $request->attributes->get('_route_params', []);
        /** @var array<string, array<string, mixed>> $alternates */
        $alternates = $request->attributes->get('_alternate_route_params', []);

        // Ordre : chaîne de requête (filtres, page), puis paramètres de la route, puis remplacements propres à la langue.
        $params = $request->query->all();
        $params = array_merge($params, $routeParams, $alternates[$locale] ?? [], ['_locale' => $locale]);

        return $this->router->generate($route, $params);
    }

    /** La route doit exister dans la langue cible et accepter GET. */
    private function isSwitchable(string $route, string $locale): bool
    {
        $definition = $this->router->getRouteCollection()->get($route.'.'.$locale);

        if (null === $definition) {
            return false;
        }

        $methods = $definition->getMethods();

        return [] === $methods || \in_array('GET', $methods, true);
    }
}
