<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Email d'annulation automatique (délai de paiement dépassé), dans la langue de la commande.
 * Appelé par `ExpiredOrderCanceller` après le commit ; lève en cas d'échec d'envoi (l'appelant journalise).
 * Seule l'annulation automatique envoie un email (ADR 0007, §6).
 */
final class OrderCancellationMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly OrderEmailContextFactory $emailContext,
        private readonly OrderPaymentDeadline $deadline,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
    ) {
    }

    public function sendExpired(Order $order): void
    {
        $customer = $order->getCustomer();
        $locale = $order->getLocale();

        $email = (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($customer->getEmail(), trim($customer->getFirstName().' '.$customer->getLastName())))
            ->subject($this->translator->trans('email.cancellation.subject', [], null, $locale))
            ->locale($locale)
            ->htmlTemplate('email/order_cancelled_expired.html.twig')
            // Contexte scalaire uniquement (pas d'entité) : sûr même si l'email transite par Messenger.
            ->context([
                'firstName' => $customer->getFirstName(),
                'orderReference' => $order->getId()->toRfc4122(),
                'delay' => $this->deadline->displayDuration(),
                'catalogueUrl' => $this->urlGenerator->generate('app_catalogue', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
                'locale' => $locale,
                ...$this->emailContext->linesAndTotal($order),
            ]);

        $this->mailer->send($email);
    }
}
