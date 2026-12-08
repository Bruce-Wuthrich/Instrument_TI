<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Ajoute `ROLE_ADMIN` à un utilisateur existant (idempotent). Utilisable en production. */
#[AsCommand(name: 'app:user:promote', description: 'Donne le rôle ROLE_ADMIN à un utilisateur')]
final class UserPromoteCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email de l\'utilisateur')]
        string $email,
    ): int {
        $user = $this->users->findOneBy(['email' => $email]);
        if (null === $user) {
            $io->error(sprintf('Aucun utilisateur avec l\'email « %s ».', $email));

            return Command::FAILURE;
        }

        if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            $io->note(sprintf('« %s » est déjà administrateur.', $email));

            return Command::SUCCESS;
        }

        $user->setRoles([...array_diff($user->getRoles(), ['ROLE_USER']), 'ROLE_ADMIN']);
        $this->em->flush();
        $io->success(sprintf('« %s » est désormais administrateur.', $email));

        return Command::SUCCESS;
    }
}
