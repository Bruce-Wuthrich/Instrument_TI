<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Service\Admin\OrderTransitionException;
use App\Service\Admin\OrderTransitionHandler;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Transitions de commande du back-office : POST + jeton CSRF propre à (commande, transition).
 */
#[IsGranted('ROLE_ADMIN')]
final class OrderTransitionController extends AbstractController
{
    public function __construct(
        private readonly OrderTransitionHandler $handler,
        private readonly AdminUrlGenerator $adminUrlGenerator,
    ) {
    }

    #[Route(
        '/admin/commandes/{id}/transition/{transition}',
        name: 'app_admin_order_transition',
        requirements: ['id' => Requirement::UUID_V7, 'transition' => 'ship|refund|cancel'],
        methods: ['POST'],
    )]
    public function __invoke(#[MapEntity(id: 'id')] Order $order, string $transition, Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::tokenId($order, $transition), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide : action annulée. Rechargez la page et réessayez.');
        } else {
            try {
                $this->addFlash('success', $this->handler->apply($order, $transition));
            } catch (OrderTransitionException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirect(
            $this->adminUrlGenerator
                ->unsetAll()
                ->setController(OrderCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($order->getId()->toRfc4122())
                ->generateUrl(),
        );
    }

    /** Identifiant de jeton CSRF (utilisé aussi par le gabarit des boutons). */
    public static function tokenId(Order $order, string $transition): string
    {
        return 'admin_order_'.$order->getId()->toRfc4122().'_'.$transition;
    }
}
