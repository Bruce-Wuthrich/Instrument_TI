<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tableau de bord du back-office : réservé à ROLE_ADMIN (en plus de l'`access_control ^/admin`).
 */
#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
#[IsGranted('ROLE_ADMIN')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(private readonly AdminUrlGenerator $adminUrlGenerator)
    {
    }

    public function index(): Response
    {
        // Page d'accueil : la liste des commandes, point d'entrée le plus utile.
        return $this->redirect($this->adminUrlGenerator->setController(OrderCrudController::class)->generateUrl());
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Instruments — Administration');
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkTo(ProductCrudController::class, 'Produits', 'internal:folder-open');
        yield MenuItem::linkTo(CategoryCrudController::class, 'Catégories', 'internal:menu-bars');
        yield MenuItem::linkTo(OrderCrudController::class, 'Commandes', 'internal:file-lines');
        yield MenuItem::linkTo(UserCrudController::class, 'Utilisateurs', 'internal:user');
        yield MenuItem::linkToUrl('Retour au site', 'internal:chevron-left', $this->generateUrl('app_home'));
    }
}
