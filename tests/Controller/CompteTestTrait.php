<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Outils communs aux tests de modification du compte (profil, mot de passe, sessions, limiteur).
 * Chaque test utilise une IP et des adresses aléatoires ; les utilisateurs ont un UUID neuf : les compteurs du
 * limiteur (clés par utilisateur), persistés dans le cache, ne se partagent donc pas entre tests ni entre exécutions.
 */
trait CompteTestTrait
{
    private function nouveauMotDePasse(): string
    {
        return 'Violoncelle-Stradivari-1707!';
    }

    /**
     * CSRF sans état : sans Origin ni Referer, le jeton serait refusé sur un POST construit à la main.
     *
     * @return array<string, string>
     */
    private function origine(): array
    {
        return ['HTTP_ORIGIN' => 'http://localhost'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr'];
        yield 'en' => ['en'];
        yield 'es' => ['es'];
        yield 'nl' => ['nl'];
    }

    private function creerClient(): KernelBrowser
    {
        // Plusieurs clients par test (sessions distinctes) : l'ancien noyau est arrêté avant d'en démarrer un nouveau.
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->setServerParameter('REMOTE_ADDR', \sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));

        return $client;
    }

    private function courriel(string $prefixe = 'compte'): string
    {
        return $prefixe.'-'.bin2hex(random_bytes(6)).'@test.fr';
    }

    private function creerUtilisateur(?string $email = null): User
    {
        return UserFactory::createOne(['email' => $email ?? $this->courriel(), 'firstName' => 'Camille', 'lastName' => 'Dupont']);
    }

    /** @param array<string, mixed> $parametres */
    private function chemin(string $route, string $langue = 'fr', array $parametres = []): string
    {
        return static::getContainer()->get('router')->generate($route, ['_locale' => $langue] + $parametres);
    }

    /** Connexion par le formulaire (le jeton de session porte alors le hash du mot de passe actuel). */
    private function seConnecter(KernelBrowser $client, string $email, string $motDePasse = UserFactory::DEMO_PASSWORD): void
    {
        $client->request('GET', '/fr/connexion');
        $client->submitForm('Se connecter', ['_username' => $email, '_password' => $motDePasse]);
    }

    private function identifiantDeSession(KernelBrowser $client): string
    {
        return $client->getRequest()->getSession()->getId();
    }

    /** Recharge l'utilisateur depuis la base (le cache de l'EntityManager est vidé). */
    private function recharger(string $email): ?User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function motDePasseValide(string $email, string $motDePasse): bool
    {
        $user = $this->recharger($email);

        return null !== $user && static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $motDePasse);
    }

    private function nombreDeDemandesDeReinitialisation(): int
    {
        return (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request');
    }
}
