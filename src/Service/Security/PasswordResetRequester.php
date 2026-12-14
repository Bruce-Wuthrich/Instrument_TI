<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Dto\ForgotPasswordData;
use App\I18n\Locales;
use App\Message\PasswordResetRequested;
use App\Security\EmailNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Reçoit une demande validée : applique le limiteur par adresse puis confie le travail au worker.
 * Ne dit jamais si un compte existe (aucune lecture en base ici).
 */
final class PasswordResetRequester
{
    public function __construct(
        #[Autowire(service: 'limiter.password_reset_email')]
        private readonly RateLimiterFactoryInterface $emailLimiter,
        private readonly MessageBusInterface $bus,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        private readonly EmailNormalizer $emails,
    ) {
    }

    /**
     * @throws PasswordResetThrottledException si la limite par adresse est atteinte
     */
    public function request(ForgotPasswordData $data, string $locale): void
    {
        $email = $this->emails->normalize($data->email);

        // Clé hachée et salée par le secret de l'application : ni adresse en clair ni empreinte devinable dans le cache des limiteurs.
        $limit = $this->emailLimiter->create(hash_hmac('sha256', $email, $this->secret))->consume();
        if (!$limit->isAccepted()) {
            throw new PasswordResetThrottledException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }

        $this->bus->dispatch(new PasswordResetRequested($email, Locales::normalize($locale)));
    }
}
