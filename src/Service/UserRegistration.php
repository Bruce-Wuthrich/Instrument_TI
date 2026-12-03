<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\RegistrationData;
use App\Entity\User;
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
    ) {
    }

    /**
     * @throws EmailAlreadyUsedException si l'email est pris entre la validation et l'écriture (inscriptions simultanées)
     */
    public function register(RegistrationData $data): User
    {
        $user = new User(mb_strtolower(trim($data->email)), trim($data->firstName), trim($data->lastName));
        $user->setRoles(['ROLE_USER']);
        $user->setPassword($this->passwordHasher->hashPassword($user, $data->plainPassword));

        $this->entityManager->persist($user);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw new EmailAlreadyUsedException('Un compte existe déjà avec cet email.', 0, $e);
        }

        return $user;
    }
}
