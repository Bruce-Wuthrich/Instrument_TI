<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Applique le nouveau mot de passe à partir d'un jeton valide (ADR 0008, §4).
 * Le changement de hash déconnecte les autres sessions du compte (comparaison du hash par le pare-feu).
 *
 * Validation et consommation du jeton sont atomiques : la demande est d'abord « réclamée » (`DELETE` conditionnel,
 * dans la transaction du changement de mot de passe) ; de deux soumissions simultanées du même jeton, une seule
 * change le mot de passe, l'autre reçoit le message « lien invalide ou expiré ».
 */
final class PasswordResetter
{
    /** Longueur du sélecteur dans le jeton public du bundle (`ResetPasswordHelper::SELECTOR_LENGTH`, privée). */
    private const int SELECTOR_LENGTH = 20;

    public function __construct(
        private readonly ResetPasswordHelperInterface $helper,
        private readonly ResetPasswordRequestRepository $requests,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly PasswordChangedMailer $changedMailer,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidPasswordResetLinkException jeton invalide, expiré, déjà utilisé ou compte supprimé
     */
    public function reset(string $token, string $plainPassword, string $locale): void
    {
        // Validation hors transaction : une exception dans `wrapInTransaction()` fermerait l'EntityManager.
        try {
            $user = $this->helper->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface $e) {
            throw new InvalidPasswordResetLinkException($e);
        }
        \assert($user instanceof User);

        $selector = substr($token, 0, self::SELECTOR_LENGTH);
        $hash = $this->hasher->hashPassword($user, $plainPassword);

        // Aucune exception levée dans la transaction (elle fermerait l'EntityManager) : un booléen à la place.
        $consumed = $this->entityManager->wrapInTransaction(function () use ($user, $selector, $hash): bool {
            // Revérification sous verrou : la demande existe encore, n'a pas expiré, et cet appel la consomme.
            if (!$this->requests->claim($selector, $user, \DateTimeImmutable::createFromInterface($this->clock->now()))) {
                return false;
            }

            $user->setPassword($hash);
            $this->entityManager->flush();
            // Toutes les demandes du compte, pas seulement celle du jeton.
            $this->requests->removeRequests($user);

            return true;
        });

        if (true !== $consumed) {
            // Demande consommée par une soumission concurrente (ou expirée) entre la validation et la transaction.
            throw new InvalidPasswordResetLinkException();
        }

        $this->logger->info('Mot de passe réinitialisé.', ['user' => $user->getId()->toRfc4122()]);

        // Après le commit : une erreur d'envoi n'annule pas la réinitialisation.
        try {
            $this->changedMailer->send($user, $locale);
        } catch (\Throwable $e) {
            $this->logger->error('Échec de l\'envoi de l\'email « mot de passe modifié ».', [
                'user' => $user->getId()->toRfc4122(),
                'exception' => $e,
            ]);
        }
    }
}
