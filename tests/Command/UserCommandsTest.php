<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class UserCommandsTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function commande(string $nom): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find($nom));
    }

    private function recharger(string $email): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    public function testPasswordGenereAfficheUneFoisEtHache(): void
    {
        UserFactory::createOne(['email' => 'a@test.fr']);
        $ancien = $this->recharger('a@test.fr')->getPassword();

        $tester = $this->commande('app:user:password');
        $tester->execute(['email' => 'a@test.fr', '--generate' => true]);

        $tester->assertCommandIsSuccessful();
        $sortie = $tester->getDisplay();
        $user = $this->recharger('a@test.fr');
        self::assertNotSame($ancien, $user->getPassword());

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $trouve = false;
        foreach (preg_split('/\s+/', $sortie) as $mot) {
            if (strlen($mot) >= 20 && $hasher->isPasswordValid($user, $mot)) {
                $trouve = true;
            }
        }
        self::assertTrue($trouve, 'Le mot de passe généré doit être affiché et valide.');
    }

    public function testPasswordSaisiInteractif(): void
    {
        UserFactory::createOne(['email' => 'b@test.fr']);

        $tester = $this->commande('app:user:password');
        $tester->setInputs(['un-mot-de-passe-solide']);
        $tester->execute(['email' => 'b@test.fr']);

        $tester->assertCommandIsSuccessful();
        $user = $this->recharger('b@test.fr');
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'un-mot-de-passe-solide'));
        self::assertStringNotContainsString('un-mot-de-passe-solide', $tester->getDisplay());
    }

    public function testPasswordRefuseUnMotDePasseTropCourt(): void
    {
        UserFactory::createOne(['email' => 'c@test.fr']);
        $ancien = $this->recharger('c@test.fr')->getPassword();

        $tester = $this->commande('app:user:password');
        $tester->setInputs(['court', 'court', 'court']);
        try {
            $tester->execute(['email' => 'c@test.fr']);
            self::fail('Un mot de passe trop court doit être refusé.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('au moins', $e->getMessage());
        }
        self::assertSame($ancien, $this->recharger('c@test.fr')->getPassword());
    }

    public function testPasswordSupprimeLesDemandesDeReinitialisationEnCoursDeCeCompteSeulement(): void
    {
        $tester = $this->commande('app:user:password');
        $user = UserFactory::createOne(['email' => 'reset@test.fr']);
        $autre = UserFactory::createOne(['email' => 'autre@test.fr']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $helper->generateResetToken($user);
        $helper->generateResetToken($autre);
        $connexion = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(2, (int) $connexion->fetchOne('SELECT COUNT(*) FROM reset_password_request'));

        $tester->execute(['email' => 'reset@test.fr', '--generate' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(1, (int) $connexion->fetchOne('SELECT COUNT(*) FROM reset_password_request'), 'Le lien déjà envoyé ne doit plus fonctionner.');
        self::assertSame(
            'autre@test.fr',
            self::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\ResetPasswordRequest::class)->findOneBy([])->getUser()->getEmail(),
            'La demande d\'un autre compte doit rester.',
        );
    }

    public function testPasswordRefuseNeSupprimePasLesDemandes(): void
    {
        $tester = $this->commande('app:user:password');
        $user = UserFactory::createOne(['email' => 'court@test.fr']);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);

        $tester->setInputs(['court', 'court', 'court']);
        try {
            $tester->execute(['email' => 'court@test.fr']);
        } catch (\RuntimeException) {
        }

        self::assertSame(1, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'), 'Un mot de passe refusé ne doit pas invalider le lien.');
    }

    public function testPasswordUtilisateurInconnu(): void
    {
        $tester = $this->commande('app:user:password');
        $statut = $tester->execute(['email' => 'inconnu@test.fr', '--generate' => true]);

        self::assertSame(1, $statut);
        self::assertStringContainsString('Aucun utilisateur', $tester->getDisplay());
    }

    public function testPromoteAjouteRoleAdmin(): void
    {
        UserFactory::createOne(['email' => 'd@test.fr']);

        $tester = $this->commande('app:user:promote');
        $tester->execute(['email' => 'd@test.fr']);

        $tester->assertCommandIsSuccessful();
        self::assertContains('ROLE_ADMIN', $this->recharger('d@test.fr')->getRoles());
    }

    public function testPromoteEstIdempotent(): void
    {
        UserFactory::createOne(['email' => 'e@test.fr', 'roles' => ['ROLE_ADMIN']]);

        $tester = $this->commande('app:user:promote');
        $tester->execute(['email' => 'e@test.fr']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('déjà administrateur', $tester->getDisplay());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $this->recharger('e@test.fr')->getRoles());
    }

    public function testPromoteUtilisateurInconnu(): void
    {
        $tester = $this->commande('app:user:promote');

        self::assertSame(1, $tester->execute(['email' => 'inconnu@test.fr']));
        self::assertStringContainsString('Aucun utilisateur', $tester->getDisplay());
    }
}
