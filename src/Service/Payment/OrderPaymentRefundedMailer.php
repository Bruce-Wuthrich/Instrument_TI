<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Enum\AutoRefundReason;
use App\Service\PriceFormatter;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Email « paiement remboursé automatiquement » (ADR 0010 §9), dans la langue de la commande.
 * À appeler APRÈS le commit du remboursement ; lève en cas d'échec d'envoi (l'appelant journalise).
 * Aucun email pour `order_not_found` : pas de destinataire fiable.
 */
class OrderPaymentRefundedMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly PriceFormatter $priceFormatter,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
    ) {
    }

    /** Clé du `select` ICU du motif ; `amount_mismatch` utilise `other`. */
    public static function reasonKey(AutoRefundReason $reason): string
    {
        return match ($reason) {
            AutoRefundReason::Expired => 'expired',
            AutoRefundReason::OrderCancelled => 'order_cancelled',
            AutoRefundReason::OutOfStock => 'out_of_stock',
            AutoRefundReason::AlreadyPaid => 'already_paid',
            AutoRefundReason::AmountMismatch, AutoRefundReason::OrderNotFound => 'other',
        };
    }

    /** @param int|null $amountInCents montant effectivement remboursé (celui encaissé), null s'il n'est pas fiable (devise inattendue) */
    public function send(Order $order, AutoRefundReason $reason, ?int $amountInCents = null): void
    {
        $customer = $order->getCustomer();
        $locale = $order->getLocale();

        $email = (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($customer->getEmail(), trim($customer->getFirstName().' '.$customer->getLastName())))
            ->subject($this->translator->trans('email.payment_refunded.subject', [], null, $locale))
            ->locale($locale)
            ->htmlTemplate('email/order_payment_refunded.html.twig')
            // Contexte scalaire uniquement (pas d'entité) : sûr même si l'email transite par Messenger.
            ->context([
                'firstName' => $customer->getFirstName(),
                'orderReference' => $order->getId()->toRfc4122(),
                'amount' => null !== $amountInCents ? $this->priceFormatter->format($amountInCents, $locale) : null,
                'reason' => self::reasonKey($reason),
                'locale' => $locale,
            ]);

        $this->mailer->send($email);
    }
}
