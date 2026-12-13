<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Dto\Account\ProfileData;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Security\EmailNormalizer;
use App\Service\EmailAlreadyUsedException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Applique la modification du profil (prénom, nom, email) de l'utilisateur connecté, données déjà validées.
 */
final class ProfileUpdater
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $registry,
        private readonly ResetPasswordRequestRepository $resetRequests,
        private readonly EmailChangedMailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly EmailNormalizer $emails,
    ) {
    }

    /**
     * @throws EmailAlreadyUsedException si l'email est pris entre la validation et l'écriture ; l'entité est alors restaurée (comme après toute autre erreur d'écriture)
     */
    public function update(User $user, ProfileData $data): ProfileChange
    {
        $firstName = trim($data->firstName);
        $lastName = trim($data->lastName);
        $email = $this->emails->normalize($data->email);

        $oldEmail = $user->getEmail();
        $oldFirstName = $user->getFirstName();
        $oldLastName = $user->getLastName();

        // Un email en base non normalisé ne diffère de la saisie que par la casse : ce n'est pas un changement.
        $emailChanged = $email !== $this->emails->normalize($oldEmail);
        if (!$emailChanged && $firstName === $oldFirstName && $lastName === $oldLastName) {
            return ProfileChange::None;
        }

        $user->setFirstName($firstName)->setLastName($lastName);
        if ($emailChanged) {
            $user->setEmail($email);
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($user, $emailChanged): void {
                $this->entityManager->flush();
                if ($emailChanged) {
                    // Les liens de réinitialisation envoyés à l'ancienne adresse deviennent inutilisables.
                    $this->resetRequests->removeRequests($user);
                }
            });
        } catch (\Throwable $e) {
            // L'entité est l'objet du jeton de session : toute erreur d'écriture rétablit les anciennes valeurs avant tout rendu.
            $user->setEmail($oldEmail)->setFirstName($oldFirstName)->setLastName($oldLastName);
            // L'EntityManager est fermé après l'exception : on en recrée un pour la suite de la requête.
            $this->registry->resetManager();

            if ($e instanceof UniqueConstraintViolationException) {
                throw new EmailAlreadyUsedException('validation.email_taken', 0, $e);
            }

            throw $e;
        }

        $this->logger->info('Profil modifié.', ['user' => $user->getId()->toRfc4122(), 'email_changed' => $emailChanged]);

        if (!$emailChanged) {
            return ProfileChange::Details;
        }

        // Après le commit : une erreur d'envoi n'annule pas le changement.
        try {
            $this->mailer->send($user, $oldEmail);
        } catch (\Throwable $e) {
            $this->logger->error('Échec de l\'envoi de l\'email « adresse modifiée ».', [
                'user' => $user->getId()->toRfc4122(),
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
        }

        return ProfileChange::Email;
    }
}
