<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;
use App\Routing\PublicUrlGenerator;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Email d'information « votre mot de passe vient d'être modifié », dans la langue de la requête (ADR 0008, §5).
 */
final class PasswordChangedMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly PublicUrlGenerator $urls,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
    ) {
    }

    public function send(User $user, string $locale): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($user->getEmail(), trim($user->getFirstName().' '.$user->getLastName())))
            ->subject($this->translator->trans('email.password_changed.subject', [], null, $locale))
            ->locale($locale)
            ->htmlTemplate('email/password_changed.html.twig')
            ->context([
                'firstName' => $user->getFirstName(),
                'forgotUrl' => $this->urls->absolute('app_forgot_password_request', ['_locale' => $locale]),
                'locale' => $locale,
            ]);

        $this->mailer->send($email);
    }
}
