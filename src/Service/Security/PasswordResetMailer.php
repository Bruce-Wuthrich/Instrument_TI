<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;
use App\Routing\PublicUrlGenerator;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Email contenant le lien de réinitialisation, dans la langue de la demande (ADR 0008, §5).
 *
 * Envoi **direct et synchrone** par le transport du mailer, jamais par `MailerInterface` : celui-ci passerait par
 * Messenger (`SendEmailMessage` routé `async`) et sérialiserait l'email, donc le jeton en clair, dans
 * `messenger_messages` (puis `failed`). Appelé par `PasswordResetRequestedHandler`, déjà exécuté par le worker :
 * une seule file, celle de `PasswordResetRequested`, dont les nouvelles tentatives couvrent les échecs d'envoi
 * (chaque tentative génère un nouveau jeton : pas d'envoi tardif d'un lien déjà expiré).
 * Le rendu Twig et le journal des emails des tests passent par l'événement `MessageEvent` du transport.
 */
final class PasswordResetMailer
{
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly TranslatorInterface $translator,
        private readonly PublicUrlGenerator $urls,
        private readonly ResetPasswordHelperInterface $helper,
        #[Autowire('%app.mailer_from%')]
        private readonly string $from,
    ) {
    }

    /**
     * @throws TransportExceptionInterface si l'envoi échoue (relancée au handler, puis à Messenger)
     */
    public function send(User $user, ResetPasswordToken $token, string $locale): void
    {
        $lifetime = $this->helper->getTokenLifetime();
        $inHours = 0 === $lifetime % 3600;

        $email = (new TemplatedEmail())
            ->from(new Address($this->from, $this->translator->trans('email.sender_name', [], null, $locale)))
            ->to(new Address($user->getEmail(), trim($user->getFirstName().' '.$user->getLastName())))
            ->subject($this->translator->trans('email.reset_password.subject', [], null, $locale))
            ->locale($locale)
            ->htmlTemplate('email/reset_password.html.twig')
            ->context([
                'firstName' => $user->getFirstName(),
                'resetUrl' => $this->urls->absolute('app_reset_password', ['token' => $token->getToken(), '_locale' => $locale]),
                'validityUnit' => $inHours ? 'hours' : 'minutes',
                'validityCount' => $inHours ? intdiv($lifetime, 3600) : max(1, intdiv($lifetime, 60)),
                'locale' => $locale,
            ]);

        $this->transport->send($email);
    }
}
