<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Payment\FakePaymentGateway;
use App\Payment\PaymentStatus;
use App\Security\Voter\OrderVoter;
use App\Service\Order\OrderPaymentDeadline;
use App\Service\Payment\PaymentProcessor;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Fausse passerelle bancaire (sandbox) ; la logique est dans `PaymentProcessor`. */
#[IsGranted('ROLE_USER')]
#[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
final class FakePaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentProcessor $processor,
        private readonly TranslatorInterface $translator,
        private readonly OrderPaymentDeadline $deadline,
    ) {
    }

    #[Route(path: ['fr' => '/paiement/{id}', 'en' => '/payment/{id}', 'es' => '/pago/{id}', 'nl' => '/betaling/{id}'], name: 'app_fake_payment', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function show(#[MapEntity(id: 'id')] Order $order): Response
    {
        if (!$this->isGranted(OrderVoter::PAY, $order)) {
            return $this->notPayable($order);
        }

        return $this->render('payment/fake.html.twig', ['order' => $order]);
    }

    #[Route(
        path: ['fr' => '/paiement/{id}/{issue}', 'en' => '/payment/{id}/{issue}', 'es' => '/pago/{id}/{issue}', 'nl' => '/betaling/{id}/{issue}'],
        name: 'app_fake_payment_issue',
        requirements: ['id' => Requirement::UUID_V7, 'issue' => FakePaymentGateway::ISSUE_SUCCESS.'|'.FakePaymentGateway::ISSUE_FAILURE.'|'.FakePaymentGateway::ISSUE_CANCEL],
        methods: ['POST'],
    )]
    public function issue(#[MapEntity(id: 'id')] Order $order, string $issue, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('fake_payment_'.$issue.'_'.$order->getId()->toRfc4122(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', $this->translator->trans('payment.flash.invalid_token'));

            return $this->redirectToRoute('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
        }

        if (!$this->isGranted(OrderVoter::PAY, $order)) {
            return $this->notPayable($order);
        }

        $result = $this->processor->process($order, $issue);
        $showOrder = $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);

        if ($result->alreadyHandled) {
            $this->addFlash('info', $this->translator->trans('payment.flash.not_pending'));

            return $showOrder;
        }

        if ($result->expired) {
            // Délai dépassé (garde `pay`, sous verrou) : inutile de retourner à la passerelle.
            $this->addFlash('error', $this->translator->trans('order.guard.payment_expired'));

            return $showOrder;
        }

        switch ($result->status) {
            case PaymentStatus::Succeeded:
                if (!$result->applied) {
                    // Transition `pay` bloquée (stock épuisé, produit retiré...) : retour à la passerelle.
                    foreach ($result->messages as $message) {
                        $this->addFlash('error', $message->trans($this->translator));
                    }

                    return $this->redirectToRoute('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
                }
                $this->addFlash('success', $this->translator->trans('payment.flash.accepted'));

                return $showOrder;

            case PaymentStatus::Cancelled:
                $this->addFlash('warning', $this->translator->trans('payment.flash.cancelled'));

                return $showOrder;

            default:
                // Échec : la commande reste en attente et payable ; retour au récapitulatif de commande (« checkout »).
                foreach ($result->messages as $message) {
                    $this->addFlash('error', $message->trans($this->translator));
                }

                return $showOrder;
        }
    }

    private function notPayable(Order $order): Response
    {
        if (OrderStatus::PendingPayment === $order->getStatus() && $this->deadline->isPassed($order)) {
            $this->addFlash('error', $this->translator->trans('order.guard.payment_expired'));
        } else {
            $this->addFlash('info', $this->translator->trans('payment.flash.not_pending'));
        }

        return $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);
    }
}
