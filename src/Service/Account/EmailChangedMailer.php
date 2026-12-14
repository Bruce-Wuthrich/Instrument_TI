<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\User;
use App\I18n\CurrentLocale;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Avis envoyé à l'ANCIENNE adresse après un changement d'email, dans la langue de la requête.
 * Sans lien d'action et sans la nouvelle adresse (l'avis peut atteindre un tiers).
 */
final class EmailChangedMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly CurrentLocale $currentLocale,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
        #[Autowire('%app.support_email%')]
        private readonly string $supportEmail,
    ) {
    }

    public function send(User $user, string $oldEmail): void
    {
        $locale = $this->currentLocale->get();

        $email = (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($oldEmail, trim($user->getFirstName().' '.$user->getLastName())))
            ->subject($this->translator->trans('email.email_changed.subject', [], null, $locale))
            ->replyTo(new Address($this->supportEmail))
            ->locale($locale)
            ->htmlTemplate('email/email_changed.html.twig')
            ->context(['firstName' => $user->getFirstName(), 'locale' => $locale, 'supportEmail' => $this->supportEmail]);

        $this->mailer->send($email);
    }
}
