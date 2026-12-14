<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Checkout\CheckoutData;
use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Form\CheckoutType;
use App\Security\Voter\OrderVoter;
use App\Service\CartService;
use App\Service\Checkout\CartChangedException;
use App\Service\Checkout\CheckoutSession;
use App\Service\Checkout\EmptyCartException;
use App\Service\Checkout\OrderBlockedException;
use App\Service\Checkout\OrderPlacer;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Passage en caisse et consultation d'une commande ; la logique est dans `OrderPlacer`. */
#[IsGranted('ROLE_USER')]
final class CheckoutController extends AbstractController
{
    public function __construct(
        private readonly CartService $cart,
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderPlacer $orderPlacer,
        private readonly TranslatorInterface $translator,
        private readonly OrderPaymentDeadline $deadline,
    ) {
    }

    #[Route(path: ['fr' => '/commande', 'en' => '/checkout', 'es' => '/pedido', 'nl' => '/bestellen'], name: 'app_checkout', methods: ['GET', 'POST'])]
    public function checkout(Request $request, #[CurrentUser] User $user): Response
    {
        $data = new CheckoutData();
        $data->shipping->firstName = $user->getFirstName();
        $data->shipping->lastName = $user->getLastName();
        $data->cartFingerprint = $this->cart->fingerprint();

        $form = $this->createForm(CheckoutType::class, $data);
        $form->handleRequest($request);

        if ([] === $this->cart->getItems()) {
            // Double soumission : la commande existe déjà, on y renvoie le client.
            $existing = $form->isSubmitted() ? $this->checkoutSession->findOrderId($data->cartFingerprint) : null;
            if (null !== $existing) {
                return $this->redirectToRoute('app_order_show', ['id' => $existing]);
            }
            $this->addFlash('warning', $this->translator->trans('checkout.empty_cart'));

            return $this->redirectToRoute('app_cart');
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $order = $this->orderPlacer->place($user, $data, $request->getLocale());

                return $this->redirectToRoute('app_order_show', ['id' => $order->getId()->toRfc4122()]);
            } catch (EmptyCartException) {
                return $this->redirectToRoute('app_cart');
            } catch (OrderBlockedException $e) {
                foreach ($e->messages as $message) {
                    $this->addFlash('error', $message->trans($this->translator));
                }

                return $this->redirectToRoute('app_cart');
            } catch (CartChangedException $e) {
                foreach ($e->notices as $notice) {
                    $this->addFlash('warning', $notice->trans($this->translator));
                }
                $this->addFlash('warning', $e->translatableMessage()->trans($this->translator));

                return $this->redirectToRoute('app_checkout');
            }
        }

        return $this->render('checkout/index.html.twig', [
            'form' => $form,
            'lines' => $this->cart->getItems(),
            'total' => $this->cart->getTotalInCents(),
            'notices' => array_map(fn (TranslatableMessage $notice): string => $notice->trans($this->translator), $this->cart->consumeNotices()),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route(path: ['fr' => '/commande/{id}', 'en' => '/order/{id}', 'es' => '/pedido/{id}', 'nl' => '/bestelling/{id}'], name: 'app_order_show', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function show(#[MapEntity(id: 'id')] Order $order, #[MapQueryParameter] ?string $payment = null): Response
    {
        $pending = OrderStatus::PendingPayment === $order->getStatus();

        return $this->render('order/show.html.twig', [
            'order' => $order,
            // Échéance de paiement (ADR 0007) : seulement pour une commande encore en attente de paiement.
            'paymentDeadline' => $pending ? $this->deadline->expiresAt($order) : null,
            'paymentExpired' => $pending && $this->deadline->isPassed($order),
            // Retour de la page de paiement (ADR 0010, §11) : simple information, jamais une preuve de paiement.
            'paymentNotice' => $pending && \in_array($payment, ['return', 'cancelled'], true) ? $payment : null,
        ]);
    }
}
