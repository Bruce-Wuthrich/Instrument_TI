<?php

declare(strict_types=1);

namespace App\Tests\Service\Account;

use App\Entity\User;
use App\Factory\UserFactory;
use App\I18n\CurrentLocale;
use App\Repository\ResetPasswordRequestRepository;
use App\Routing\PublicUrlGenerator;
use App\Service\Account\PasswordChanger;
use App\Service\Security\PasswordChangedMailer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** `PasswordChanger` : hash, demandes de réinitialisation, restauration du hash en cas d'erreur d'écriture, envoi d'email non bloquant. */
final class PasswordChangerTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const string NOUVEAU = 'Violoncelle-Stradivari-1707!';

    /** @var list<array{string, string, array<mixed>}> */
    private array $journal = [];

    private function journal(): AbstractLogger
    {
        return new class($this->journal) extends AbstractLogger {
            /** @param list<array{string, string, array<mixed>}> $enregistrements */
            public function __construct(private array &$enregistrements)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->enregistrements[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    private function changer(?MailerInterface $mailer = null, ?ResetPasswordRequestRepository $demandes = null): PasswordChanger
    {
        $c = self::getContainer();
        $avis = null === $mailer
            ? $c->get(PasswordChangedMailer::class)
            : new PasswordChangedMailer($mailer, $c->get('translator'), $c->get(PublicUrlGenerator::class), 'boutique@test.local');

        return new PasswordChanger(
            $c->get(UserPasswordHasherInterface::class),
            $c->get(EntityManagerInterface::class),
            $c->get(ManagerRegistry::class),
            $demandes ?? $c->get(ResetPasswordRequestRepository::class),
            $avis,
            new CurrentLocale(new RequestStack()),
            $this->journal(),
        );
    }

    private function valide(string $email, string $motDePasse): bool
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($em->getRepository(User::class)->findOneBy(['email' => $email]), $motDePasse);
    }

    public function testChangeLeHashEnvoieLEmailEtJournaliseSansDonneesPersonnelles(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);

        $this->changer()->change($user, self::NOUVEAU);

        self::assertTrue($this->valide('a@test.fr', self::NOUVEAU));
        self::assertFalse($this->valide('a@test.fr', UserFactory::DEMO_PASSWORD));
        self::assertEmailCount(1);
        $texte = json_encode($this->journal, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('a@test.fr', $texte);
        self::assertStringNotContainsString(self::NOUVEAU, $texte);
        self::assertStringContainsString($user->getId()->toRfc4122(), $texte);
    }

    public function testUneErreurDEcritureRestaureLAncienHashEtRelanceLException(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $ancienHash = $user->getPassword();
        // La suppression des demandes échoue dans la transaction : tout est annulé.
        $demandes = $this->createStub(ResetPasswordRequestRepository::class);
        $demandes->method('removeRequests')->willThrowException(new \RuntimeException('panne d\'écriture'));

        try {
            $this->changer(null, $demandes)->change($user, self::NOUVEAU);
            self::fail('L\'exception d\'écriture doit être relancée.');
        } catch (\RuntimeException $e) {
            self::assertSame('panne d\'écriture', $e->getMessage());
        }

        self::assertSame($ancienHash, $user->getPassword(), 'L\'entité (objet du jeton de session) retrouve l\'ancien hash.');
        self::assertTrue($this->valide('a@test.fr', UserFactory::DEMO_PASSWORD), 'Rien n\'a été écrit en base.');
        self::assertEmailCount(0);
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->isOpen(), 'L\'EntityManager est utilisable ensuite.');
    }

    public function testUneErreurDEnvoiNAnnulePasLeChangementEtEstJournalisee(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $panne = $this->createStub(MailerInterface::class);
        $panne->method('send')->willThrowException(new TransportException('SMTP indisponible pour a@test.fr', 421));

        $this->changer($panne)->change($user, self::NOUVEAU);

        self::assertTrue($this->valide('a@test.fr', self::NOUVEAU), 'Le changement est conservé.');
        $erreurs = array_values(array_filter($this->journal, static fn (array $e): bool => 'error' === $e[0]));
        self::assertCount(1, $erreurs, 'L\'échec d\'envoi est journalisé.');
        // Seuls la classe et le code de l'exception sont journalisés : ni l'exception, ni l'adresse.
        self::assertSame(['user', 'exception', 'code'], array_keys($erreurs[0][2]));
        self::assertSame(TransportException::class, $erreurs[0][2]['exception']);
        self::assertSame(421, $erreurs[0][2]['code']);
        $tout = json_encode($this->journal, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('a@test.fr', $tout);
        self::assertStringNotContainsString('SMTP indisponible', $tout);
    }
}
