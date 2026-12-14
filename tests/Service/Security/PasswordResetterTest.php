<?php

declare(strict_types=1);

namespace App\Tests\Service\Security;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Repository\ResetPasswordRequestRepository;
use App\Routing\PublicUrlGenerator;
use App\Service\Security\InvalidPasswordResetLinkException;
use App\Service\Security\PasswordChangedMailer;
use App\Service\Security\PasswordResetter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class PasswordResetterTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function resetter(?MailerInterface $mailer = null, ?ResetPasswordHelperInterface $helper = null): PasswordResetter
    {
        $c = self::getContainer();
        $changed = null === $mailer
            ? $c->get(PasswordChangedMailer::class)
            : new PasswordChangedMailer($mailer, $c->get('translator'), $c->get(PublicUrlGenerator::class), 'boutique@test.local');

        return new PasswordResetter(
            $helper ?? $c->get(ResetPasswordHelperInterface::class),
            $c->get(ResetPasswordRequestRepository::class),
            $c->get(UserPasswordHasherInterface::class),
            $c->get(EntityManagerInterface::class),
            $changed,
            new NullLogger(),
            $c->get(ClockInterface::class),
        );
    }

    public function testUneErreurDEnvoiDeLEmailDeConfirmationNAnnulePasLaReinitialisation(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $jeton = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();
        $panne = $this->createStub(MailerInterface::class);
        $panne->method('send')->willThrowException(new TransportException('SMTP indisponible'));

        $this->resetter($panne)->reset($jeton, 'Nouveau-Mot-De-Passe-Solide-42!', 'fr');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $recharge = $em->getRepository(User::class)->findOneBy(['email' => 'a@test.fr']);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($recharge, 'Nouveau-Mot-De-Passe-Solide-42!'));
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'));
    }

    public function testUnJetonInconnuLeveLExceptionUniqueEtNeChangeRien(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $ancienHash = $user->getPassword();

        try {
            $this->resetter()->reset(str_repeat('a', 40), 'Nouveau-Mot-De-Passe-Solide-42!', 'fr');
            self::fail('Un jeton inconnu doit lever InvalidPasswordResetLinkException.');
        } catch (InvalidPasswordResetLinkException $e) {
            self::assertSame('Lien de réinitialisation invalide ou expiré.', $e->getMessage());
        }

        self::getContainer()->get(EntityManagerInterface::class)->refresh($user);
        self::assertSame($ancienHash, $user->getPassword());
        self::assertEmailCount(0);
    }

    public function testToutesLesDemandesDuCompteSontSupprimeesMaisPasCellesDesAutres(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $autre = UserFactory::createOne(['email' => 'b@test.fr']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $jeton = $helper->generateResetToken($user)->getToken();
        $helper->generateResetToken($autre);
        // Seconde demande du même compte, insérée en contournant la limite de 15 min.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE reset_password_request SET requested_at = DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        $em->clear();
        $user = $em->find(User::class, $user->getId());
        $helper->generateResetToken($user);
        self::assertSame(3, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'));

        $this->resetter()->reset($jeton, 'Nouveau-Mot-De-Passe-Solide-42!', 'fr');

        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'), 'Seule la demande de l\'autre compte doit rester.');
    }

    /**
     * Deux soumissions simultanées du même jeton : la seconde a validé le jeton avant que la première ne le consomme
     * (entrelacement reproduit par un helper qui exécute la première réinitialisation juste après la validation).
     * La consommation sous verrou ne laisse gagner que la première : la seconde reçoit l'exception unique et
     * n'écrase pas le mot de passe.
     */
    public function testDeuxSoumissionsSimultaneesDuMemeJetonUneSeuleAboutit(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $vrai = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $jeton = $vrai->generateResetToken($user)->getToken();
        $premiere = $this->resetter();
        $entrelace = $this->createStub(ResetPasswordHelperInterface::class);
        $entrelace->method('validateTokenAndFetchUser')->willReturnCallback(static function (string $t) use ($vrai, $premiere): object {
            $valide = $vrai->validateTokenAndFetchUser($t);
            // La première soumission aboutit entre la validation et la consommation de la seconde.
            $premiere->reset($t, 'Premier-Mot-De-Passe-Solide-42!', 'fr');

            return $valide;
        });

        try {
            $this->resetter(helper: $entrelace)->reset($jeton, 'Second-Mot-De-Passe-Solide-42!', 'fr');
            self::fail('La seconde soumission doit lever InvalidPasswordResetLinkException.');
        } catch (InvalidPasswordResetLinkException $e) {
            self::assertSame('Lien de réinitialisation invalide ou expiré.', $e->getMessage());
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($em->isOpen(), 'L\'EntityManager doit rester utilisable.');
        $em->clear();
        $recharge = $em->getRepository(User::class)->findOneBy(['email' => 'a@test.fr']);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($recharge, 'Premier-Mot-De-Passe-Solide-42!'));
        self::assertFalse($hasher->isPasswordValid($recharge, 'Second-Mot-De-Passe-Solide-42!'));
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'));
        self::assertEmailCount(1, message: 'Un seul email « mot de passe modifié ».');
    }

    /** Demande expirée entre la validation et la transaction : non consommée, mot de passe inchangé. */
    public function testUneDemandeExpireeAuMomentDeLaConsommationNEstPasConsommee(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $ancienHash = $user->getPassword();
        $vrai = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $jeton = $vrai->generateResetToken($user)->getToken();
        $connexion = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $expirant = $this->createStub(ResetPasswordHelperInterface::class);
        $expirant->method('validateTokenAndFetchUser')->willReturnCallback(static function (string $t) use ($vrai, $connexion): object {
            $valide = $vrai->validateTokenAndFetchUser($t);
            $connexion->executeStatement('UPDATE reset_password_request SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)');

            return $valide;
        });

        try {
            $this->resetter(helper: $expirant)->reset($jeton, 'Nouveau-Mot-De-Passe-Solide-42!', 'fr');
            self::fail('Exception attendue.');
        } catch (InvalidPasswordResetLinkException) {
        }

        self::assertSame($ancienHash, $this->hashEnBase('a@test.fr'));
        self::assertSame(1, (int) $connexion->fetchOne('SELECT COUNT(*) FROM reset_password_request'));
        self::assertEmailCount(0);
    }

    private function hashEnBase(string $email): string
    {
        return (string) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT password FROM `user` WHERE email = ?', [$email]);
    }
}
