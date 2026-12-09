<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Page panier : ouverte aux anonymes ; toute la logique est dans `CartLiveComponent`. */
final class CartController extends AbstractController
{
    #[Route(path: ['fr' => '/panier', 'en' => '/cart', 'es' => '/carrito', 'nl' => '/winkelwagen'], name: 'app_cart', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('cart/index.html.twig');
    }
}
