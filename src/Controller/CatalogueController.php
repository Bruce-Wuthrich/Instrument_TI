<?php

declare(strict_types=1);

namespace App\Controller;

use App\Catalogue\CategorySlugResolver;
use App\Dto\CatalogueQuery;
use App\I18n\Locales;
use App\Repository\ProductRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

final class CatalogueController extends AbstractController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly CategorySlugResolver $slugResolver,
    ) {
    }

    #[Route(path: ['fr' => '/catalogue', 'en' => '/catalogue', 'es' => '/catalogo', 'nl' => '/catalogus'], name: 'app_catalogue', methods: ['GET'])]
    public function index(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CatalogueQuery $query = new CatalogueQuery(),
    ): Response {
        return $this->render('catalogue/index.html.twig', [
            'category' => null,
            'query' => $query,
            'result' => $this->products->findPage(null, $query),
        ]);
    }

    #[Route(path: ['fr' => '/catalogue/{slug}', 'en' => '/catalogue/{slug}', 'es' => '/catalogo/{slug}', 'nl' => '/catalogus/{slug}'], name: 'app_catalogue_category', methods: ['GET'], requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'])]
    public function category(
        string $slug,
        Request $request,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CatalogueQuery $query = new CatalogueQuery(),
    ): Response {
        $match = $this->slugResolver->resolve($slug, $request->getLocale());
        if (null === $match) {
            throw $this->createNotFoundException();
        }
        $category = $match->category;

        if (!$match->canonical) {
            // Slug français d'une catégorie traduite : 301 vers le slug de la langue ; seuls les paramètres
            // connus du catalogue (déjà validés par le DTO) sont conservés, la langue est celle de la requête.
            return $this->redirectToRoute(
                'app_catalogue_category',
                [
                    ...$query->toParams(),
                    ...($query->page > 1 ? ['page' => (string) $query->page] : []),
                    'slug' => $category->getLocalizedSlug($request->getLocale()),
                    '_locale' => $request->getLocale(),
                ],
                Response::HTTP_MOVED_PERMANENTLY,
            );
        }

        // Sélecteur de langue (ADR 0006 § 3) : `locale => ['slug' => slug de la catégorie dans cette langue]`.
        $request->attributes->set('_alternate_route_params', array_combine(
            Locales::SUPPORTED,
            array_map(static fn (string $locale): array => ['slug' => $category->getLocalizedSlug($locale)], Locales::SUPPORTED),
        ));

        return $this->render('catalogue/index.html.twig', [
            'category' => $category,
            'query' => $query,
            'result' => $this->products->findPage($category, $query),
        ]);
    }
}
