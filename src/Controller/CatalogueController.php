<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\CatalogueQuery;
use App\Entity\Category;
use App\Repository\ProductRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

final class CatalogueController extends AbstractController
{
    public function __construct(private readonly ProductRepository $products)
    {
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
        #[MapEntity(mapping: ['slug' => 'slug'])] Category $category,
        Request $request,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CatalogueQuery $query = new CatalogueQuery(),
    ): Response {
        // Point d'extension du sélecteur de langue (ADR 0006) : `locale => ['slug' => slug de la catégorie dans cette langue]`.
        // Tant que les slugs traduits n'existent pas (lot 4), le slug français sert dans toutes les langues.
        $request->attributes->set('_alternate_route_params', []);

        return $this->render('catalogue/index.html.twig', [
            'category' => $category,
            'query' => $query,
            'result' => $this->products->findPage($category, $query),
        ]);
    }
}
