<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Payment\FakePaymentGateway;
use App\Payment\PaymentStatus;
use App\Security\Voter\OrderVoter;
use App\Service\Payment\PaymentProcessor;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Fausse passerelle bancaire (sandbox) ; la logique est dans `PaymentProcessor`. */
#[IsGranted('ROLE_USER')]
#[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
final class FakePaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentProcessor $processor,
    ) {
    }

    #[Route('/paiement/{id}', name: 'app_fake_payment', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function show(#[MapEntity(id: 'id')] Order $order): Response
    {
        if (!$this->isGranted(OrderVoter::PAY, $order)) {
            return $this->notPayable($order);
        }

        return $this->render('payment/fake.html.twig', ['order' => $order]);
    }

    #[Route(
        '/paiement/{id}/{issue}',
        name: 'app_fake_payment_issue',
        requirements: ['id' => Requirement::UUID_V7, 'issue' => FakePaymentGateway::ISSUE_SUCCESS.'|'.FakePaymentGateway::ISSUE_FAILURE.'|'.FakePaymentGateway::ISSUE_CANCEL],
        methods: ['POST'],
    )]
    public function issue(#[MapEntity(id: 'id')] Order $order, string $issue, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('fake_payment_'.$issue.'_'.$order->getId()->toRfc4122(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, veuillez réessayer.');

            return $this->redirectToRoute('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
        }

        if (!$this->isGranted(OrderVoter::PAY, $order)) {
            return $this->notPayable($order);
        }

        $result = $this->processor->process($order, $issue);
        $showOrder = $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);

        if ($result->alreadyHandled) {
            $this->addFlash('info', 'Cette commande n\'est plus en attente de paiement.');

            return $showOrder;
        }

        switch ($result->status) {
            case PaymentStatus::Succeeded:
                if (!$result->applied) {
                    // Transition `pay` bloquée (stock épuisé, produit retiré...) : retour à la passerelle.
                    foreach ($result->messages as $message) {
                        $this->addFlash('error', $message);
                    }

                    return $this->redirectToRoute('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
                }
                $this->addFlash('success', 'Paiement accepté : merci pour votre commande. Un email de confirmation vous a été envoyé.');

                return $showOrder;

            case PaymentStatus::Cancelled:
                $this->addFlash('warning', 'Paiement abandonné : la commande a été annulée.');

                return $showOrder;

            default:
                // Échec : la commande reste en attente et payable ; retour au récapitulatif de commande (« checkout »).
                foreach ($result->messages as $message) {
                    $this->addFlash('error', $message);
                }

                return $showOrder;
        }
    }

    private function notPayable(Order $order): Response
    {
        $this->addFlash('info', 'Cette commande n\'est plus en attente de paiement.');

        return $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);
    }
}
