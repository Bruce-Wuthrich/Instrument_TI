<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\User;
use App\I18n\CurrentLocale;
use App\Repository\ResetPasswordRequestRepository;
use App\Service\Security\PasswordChangedMailer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Change le mot de passe de l'utilisateur connecté (mot de passe actuel et robustesse déjà validés).
 * Le changement de hash déconnecte les autres sessions du compte (comparaison du hash par le pare-feu).
 */
final class PasswordChanger
{
    public function __construct(
        private readonly UserPasswordHasherInterface $hasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $registry,
        private readonly ResetPasswordRequestRepository $resetRequests,
        private readonly PasswordChangedMailer $mailer,
        private readonly CurrentLocale $locale,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function change(User $user, string $newPlainPassword): void
    {
        $hash = $this->hasher->hashPassword($user, $newPlainPassword);
        $oldHash = $user->getPassword();

        try {
            $this->entityManager->wrapInTransaction(function () use ($user, $hash): void {
                $user->setPassword($hash);
                $this->entityManager->flush();
                // Les liens de réinitialisation en circulation deviennent inutilisables.
                $this->resetRequests->removeRequests($user);
            });
        } catch (\Throwable $e) {
            // L'entité est l'objet du jeton de session : on rétablit l'ancien hash, seul présent en base.
            $user->setPassword($oldHash);
            $this->registry->resetManager();

            throw $e;
        }

        $this->logger->info('Mot de passe modifié depuis le compte.', ['user' => $user->getId()->toRfc4122()]);

        // Après le commit : une erreur d'envoi n'annule pas le changement.
        try {
            $this->mailer->send($user, $this->locale->get());
        } catch (\Throwable $e) {
            $this->logger->error('Échec de l\'envoi de l\'email « mot de passe modifié ».', [
                'user' => $user->getId()->toRfc4122(),
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
        }
    }
}
