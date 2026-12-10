<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Service\PriceFormatter;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Email de confirmation de commande, envoyé APRÈS le commit.
 *
 * `OrderPaidSubscriber` (completed.pay, donc avant le commit) se contente d'appeler `remember()` ;
 * `PaymentProcessor` appelle `sendPending()` une fois la transaction validée. Ainsi un rollback
 * n'envoie jamais d'email, et une panne SMTP n'annule pas un paiement déjà encaissé (elle est journalisée).
 */
class OrderConfirmationMailer implements ResetInterface
{
    /** @var list<Order> */
    private array $pending = [];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly PriceFormatter $priceFormatter,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
    ) {
    }

    public function remember(Order $order): void
    {
        $this->pending[] = $order;
    }

    /** Vide les emails mémorisés (rollback ou fin de requête / de message pour un process long). */
    public function reset(): void
    {
        $this->pending = [];
    }

    public function sendPending(): void
    {
        $orders = $this->pending;
        $this->pending = [];

        foreach ($orders as $order) {
            try {
                $this->mailer->send($this->buildEmail($order));
            } catch (\Throwable $e) {
                $this->logger->error('Échec de l\'envoi de l\'email de confirmation de commande.', [
                    'order' => $order->getId()->toRfc4122(),
                    'exception' => $e,
                ]);
            }
        }
    }

    private function buildEmail(Order $order): TemplatedEmail
    {
        $customer = $order->getCustomer();
        $locale = $order->getLocale();
        $lines = [];
        foreach ($order->getItems() as $item) {
            $lines[] = [
                'name' => $item->getProductName(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $this->priceFormatter->format($item->getUnitPriceInCents(), $locale),
                'lineTotal' => $this->priceFormatter->format($item->getLineTotalInCents(), $locale),
            ];
        }

        return (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($customer->getEmail(), trim($customer->getFirstName().' '.$customer->getLastName())))
            ->subject($this->translator->trans('email.confirmation.subject', [], null, $locale))
            ->locale($locale)
            ->htmlTemplate('email/order_confirmation.html.twig')
            // Contexte scalaire uniquement (pas d'entité) : sûr même si l'email transite par Messenger.
            ->context([
                'firstName' => $customer->getFirstName(),
                'orderReference' => $order->getId()->toRfc4122(),
                'paymentReference' => $order->getPaymentReference(),
                'lines' => $lines,
                'total' => $this->priceFormatter->format($order->getTotalInCents(), $locale),
                'locale' => $locale,
            ]);
    }
}
