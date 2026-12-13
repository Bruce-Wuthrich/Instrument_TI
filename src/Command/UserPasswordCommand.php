<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Change le mot de passe d'un utilisateur : saisie masquée, ou génération aléatoire affichée une seule fois.
 * Utilisable en production (aucune dépendance de dev) ; le mot de passe n'est jamais journalisé.
 */
#[AsCommand(name: 'app:user:password', description: 'Change le mot de passe d\'un utilisateur (saisie masquée ou génération aléatoire)')]
final class UserPasswordCommand
{
    private const MIN_LENGTH = 10;

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly EntityManagerInterface $em,
        private readonly ResetPasswordRequestRepository $resetRequests,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email de l\'utilisateur')]
        string $email,
        #[Option(description: 'Génère un mot de passe aléatoire et l\'affiche une fois')]
        bool $generate = false,
    ): int {
        $user = $this->users->findOneBy(['email' => $email]);
        if (null === $user) {
            $io->error(sprintf('Aucun utilisateur avec l\'email « %s ».', $email));

            return Command::FAILURE;
        }

        if ($generate) {
            $plain = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        } else {
            $question = new Question('Nouveau mot de passe (saisie masquée)');
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $question->setValidator(static function (?string $value): string {
                if (null === $value || mb_strlen($value) < self::MIN_LENGTH) {
                    throw new \RuntimeException(sprintf('Le mot de passe doit contenir au moins %d caractères.', self::MIN_LENGTH));
                }

                return $value;
            });
            $question->setMaxAttempts(3);
            $plain = $io->askQuestion($question);
        }

        // Le hash et la suppression des demandes de réinitialisation en cours (ADR 0008, §9) dans une même transaction :
        // un lien déjà envoyé ne permet plus de changer le mot de passe fixé par l'opérateur.
        $hash = $this->hasher->hashPassword($user, $plain);
        $this->em->wrapInTransaction(function () use ($user, $hash): void {
            $user->setPassword($hash);
            $this->em->flush();
            $this->resetRequests->removeRequests($user);
        });

        if ($generate) {
            $io->success('Mot de passe mis à jour. Mot de passe généré (affiché une seule fois) :');
            $io->writeln($plain);
        } else {
            $io->success('Mot de passe mis à jour.');
        }

        return Command::SUCCESS;
    }
}
