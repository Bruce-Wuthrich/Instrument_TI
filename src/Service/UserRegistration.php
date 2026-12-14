<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\RegistrationData;
use App\Entity\User;
use App\Security\EmailNormalizer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Crée un compte client (ROLE_USER) à partir des données d'inscription validées.
 */
final class UserRegistration
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EmailNormalizer $emails,
    ) {
    }

    /**
     * @throws EmailAlreadyUsedException si l'email est pris entre la validation et l'écriture (inscriptions simultanées)
     */
    public function register(RegistrationData $data): User
    {
        // Garanti par la validation (NotBlank) : `plainPassword` n'est jamais nul ici.
        \assert(null !== $data->plainPassword);

        $user = new User($this->emails->normalize($data->email), trim($data->firstName), trim($data->lastName));
        $user->setRoles(['ROLE_USER']);
        $user->setPassword($this->passwordHasher->hashPassword($user, $data->plainPassword));

        $this->entityManager->persist($user);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw new EmailAlreadyUsedException('registration.email_taken', 0, $e);
        }

        return $user;
    }
}
