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
    /** Paramètres de requête propres aux pages (catalogue) repris dans le sélecteur de langue. */
    public const QUERY_PARAMETERS = ['sort', 'page', 'rare'];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly RouterInterface $router,
    ) {
    }

    public function generate(string $locale, bool $withQuery = true): string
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

        // Ordre : paramètres de requête connus (filtres, page), puis paramètres de la route, puis remplacements propres à la langue.
        // Jamais de clé inconnue ni commençant par « _ » (`_locale`, `_fragment`…), ni de valeur non scalaire ; `hreflang` sans requête.
        $params = $withQuery ? $this->knownQuery($request->query->all()) : [];
        $params = array_merge($params, $routeParams, $alternates[$locale] ?? [], ['_locale' => $locale]);

        return $this->router->generate($route, $params);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, string>
     */
    private function knownQuery(array $query): array
    {
        $known = [];
        foreach (self::QUERY_PARAMETERS as $key) {
            if (isset($query[$key]) && \is_string($query[$key])) {
                $known[$key] = $query[$key];
            }
        }

        return $known;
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
