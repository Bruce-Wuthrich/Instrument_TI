<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\CategoryRepository;
use App\Repository\ProductRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly ProductRepository $products,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('home/index.html.twig', [
            'roots' => $this->categories->findRootsWithChildren(),
            'rareProducts' => $this->products->findLatest(4, rareOnly: true),
            'latestProducts' => $this->products->findLatest(8),
        ]);
    }
}
