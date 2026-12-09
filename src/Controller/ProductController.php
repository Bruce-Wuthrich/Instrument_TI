<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Product;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

final class ProductController extends AbstractController
{
    /** 404 si le produit est absent ou non publié (la requête ne renvoie que les publiés). */
    #[Route(path: ['fr' => '/produit/{id}', 'en' => '/product/{id}', 'es' => '/producto/{id}', 'nl' => '/product/{id}'], name: 'app_product_show', methods: ['GET'], requirements: ['id' => Requirement::UUID_V7])]
    public function show(
        #[MapEntity(expr: 'repository.findOnePublished(id)')] Product $product,
    ): Response {
        return $this->render('product/show.html.twig', ['product' => $product]);
    }
}
