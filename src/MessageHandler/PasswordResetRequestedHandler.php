<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PasswordResetRequested;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Service\Security\PasswordResetMailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use SymfonyCasts\Bundle\ResetPassword\Exception\TooManyPasswordRequestsException;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Traite une demande de réinitialisation hors requête (ADR 0008, §3) : compte inconnu ou demande trop rapprochée
 * = retour silencieux ; sinon création du jeton et envoi **synchrone** de l'email par le transport du mailer
 * (`PasswordResetMailer`), sans second message Messenger : le jeton n'est jamais écrit dans `messenger_messages`.
 * Un échec d'envoi est relancé : les nouvelles tentatives sont celles de ce message (`async`, 3 tentatives).
 */
#[AsMessageHandler]
final class PasswordResetRequestedHandler
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly ResetPasswordHelperInterface $helper,
        private readonly PasswordResetMailer $mailer,
        private readonly ResetPasswordRequestRepository $requests,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(PasswordResetRequested $message): void
    {
        $user = $this->users->findOneBy(['email' => $message->email]);
        if (null === $user) {
            // Jamais l'adresse dans le journal.
            $this->logger->debug('Demande de réinitialisation pour un compte inconnu.');

            return;
        }

        try {
            $token = $this->helper->generateResetToken($user);
        } catch (TooManyPasswordRequestsException) {
            $this->logger->info('Demande de réinitialisation ignorée (trop rapprochée).', ['user' => $user->getId()->toRfc4122()]);

            return;
        }

        try {
            $this->mailer->send($user, $token, $message->locale);
        } catch (\Throwable $e) {
            // Supprime seulement la demande tout juste créée (repérée par son sélecteur : `removeResetRequest()` du bundle supprimerait toutes celles du compte) pour que la nouvelle tentative
            // de Messenger ne soit pas bloquée par la limite de 15 min ; les demandes antérieures du compte restent valables.
            try {
                $this->requests->removeBySelector(substr($token->getToken(), 0, 20));
            } catch (\Throwable $cleanup) {
                $this->logger->error('Échec de la suppression de la demande après un échec d\'envoi.', ['user' => $user->getId()->toRfc4122(), 'exception' => $cleanup]);
            }

            throw $e;
        }
    }
}
