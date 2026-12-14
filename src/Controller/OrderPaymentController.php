<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Payment\PaymentOrderNotPendingException;
use App\Payment\PaymentUnavailableException;
use App\Security\Voter\OrderVoter;
use App\Service\Payment\NotPayableNotifier;
use App\Service\Payment\PaymentBlockedException;
use App\Service\Payment\PaymentInitiator;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Démarrage du paiement d'une commande avec la passerelle active (ADR 0010) ; la logique est dans `PaymentInitiator`. */
#[IsGranted('ROLE_USER')]
#[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
final class OrderPaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentInitiator $initiator,
        private readonly NotPayableNotifier $notPayable,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: ['fr' => '/commande/{id}/paiement', 'en' => '/order/{id}/payment', 'es' => '/pedido/{id}/pago', 'nl' => '/bestelling/{id}/betaling'],
        name: 'app_order_pay',
        requirements: ['id' => Requirement::UUID_V7],
        methods: ['POST'],
    )]
    public function pay(#[MapEntity(id: 'id')] Order $order, Request $request): Response
    {
        $showOrder = $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);

        if (!$this->isCsrfTokenValid('order_pay_'.$order->getId()->toRfc4122(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', $this->translator->trans('payment.flash.invalid_token'));

            return $showOrder;
        }

        if (!$this->isGranted(OrderVoter::PAY, $order)) {
            $this->notPayable->notify($order);

            return $showOrder;
        }

        try {
            $url = $this->initiator->start($order);
        } catch (PaymentBlockedException $e) {
            foreach ($e->messages as $message) {
                $this->addFlash('error', $message->trans($this->translator));
            }

            return $showOrder;
        } catch (PaymentOrderNotPendingException) {
            $this->addFlash('info', $this->translator->trans('payment.flash.not_pending'));

            return $showOrder;
        } catch (PaymentUnavailableException $e) {
            $this->addFlash('error', (new TranslatableMessage($e->reason->translationKey()))->trans($this->translator));

            return $showOrder;
        }

        // 303 : la redirection suit un POST ; l'URL est soit interne (passerelle factice), soit la page hébergée de Stripe.
        return $this->redirect($url, Response::HTTP_SEE_OTHER);
    }
}
