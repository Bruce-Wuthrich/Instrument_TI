<?php

declare(strict_types=1);

namespace App\Tests\Service\Account;

use App\Dto\Account\ProfileData;
use App\Entity\User;
use App\Factory\UserFactory;
use App\I18n\CurrentLocale;
use App\Repository\ResetPasswordRequestRepository;
use App\Service\Account\EmailChangedMailer;
use App\Service\Account\ProfileChange;
use App\Service\Account\ProfileUpdater;
use App\Service\EmailAlreadyUsedException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** `ProfileUpdater` : aucune écriture sans changement, course à l'écriture, envoi d'email non bloquant, journal sans données personnelles. */
final class ProfileUpdaterTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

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

    private function updater(?MailerInterface $mailer = null): ProfileUpdater
    {
        $c = self::getContainer();
        $avis = null === $mailer
            ? $c->get(EmailChangedMailer::class)
            : new EmailChangedMailer($mailer, $c->get('translator'), new CurrentLocale(new RequestStack()), 'boutique@test.local', 'support@test.local');

        return new ProfileUpdater(
            $c->get(EntityManagerInterface::class),
            $c->get(ManagerRegistry::class),
            $c->get(ResetPasswordRequestRepository::class),
            $avis,
            $this->journal(),
            new \App\Security\EmailNormalizer(),
        );
    }

    private function donnees(string $prenom, string $nom, string $email): ProfileData
    {
        $d = new ProfileData();
        $d->firstName = $prenom;
        $d->lastName = $nom;
        $d->email = $email;

        return $d;
    }

    private function recharger(string $email): ?User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    public function testAucuneModificationNEcritRienEtNEnvoieRien(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr', 'firstName' => 'Camille', 'lastName' => 'Dupont']);

        $resultat = $this->updater()->update($user, $this->donnees(' Camille ', 'Dupont', ' A@TEST.fr '));

        self::assertSame(ProfileChange::None, $resultat, 'Casse, espaces : pas un changement.');
        self::assertEmailCount(0);
        self::assertSame([], $this->journal, 'Rien n\'est journalisé quand rien ne change.');
    }

    public function testPrenomEtNomSeulsRenvoientDetailsSansEmail(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);

        $resultat = $this->updater()->update($user, $this->donnees('Élodie', 'Martin', 'a@test.fr'));

        self::assertSame(ProfileChange::Details, $resultat);
        self::assertSame('Élodie', $this->recharger('a@test.fr')->getFirstName());
        self::assertEmailCount(0);
    }

    public function testUnChangementDEmailRenvoieEmailEtEnvoieLAvisALAncienneAdresse(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'ancien@test.fr']);

        $resultat = $this->updater()->update($user, $this->donnees($user->getFirstName(), $user->getLastName(), 'Nouveau@Test.fr'));

        self::assertSame(ProfileChange::Email, $resultat);
        self::assertNull($this->recharger('ancien@test.fr'));
        self::assertNotNull($this->recharger('nouveau@test.fr'));
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', 'ancien@test.fr');
    }

    public function testLeJournalNeContientNiLesAdressesNiLeNom(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'ancien@test.fr', 'firstName' => 'Camille', 'lastName' => 'Dupont']);

        $this->updater()->update($user, $this->donnees('Camille', 'Dupont', 'nouveau@test.fr'));

        self::assertNotSame([], $this->journal);
        $texte = json_encode($this->journal, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('ancien@test.fr', $texte);
        self::assertStringNotContainsString('nouveau@test.fr', $texte);
        self::assertStringNotContainsString('Dupont', $texte);
        self::assertStringContainsString($user->getId()->toRfc4122(), $texte, 'L\'UUID identifie l\'utilisateur dans le journal.');
    }

    public function testUneViolationDUniciteALEcritureLeveEmailAlreadyUsedEtRestaureLEntite(): void
    {
        self::bootKernel();
        UserFactory::createOne(['email' => 'pris@test.fr']);
        $user = UserFactory::createOne(['email' => 'moi@test.fr', 'firstName' => 'Camille', 'lastName' => 'Dupont']);

        // Insertion concurrente simulée : la validation (hors service) a laissé passer, la base refuse à l'écriture.
        try {
            $this->updater()->update($user, $this->donnees('Autre', 'Nom', 'pris@test.fr'));
            self::fail('Une EmailAlreadyUsedException était attendue.');
        } catch (EmailAlreadyUsedException $e) {
            self::assertSame('validation.email_taken', $e->getMessage());
            self::assertInstanceOf(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class, $e->getPrevious());
        }

        self::assertSame('moi@test.fr', $user->getEmail(), 'L\'entité (objet du jeton de session) retrouve son email.');
        self::assertSame('Camille', $user->getFirstName());
        self::assertSame('Dupont', $user->getLastName());
        self::assertEmailCount(0, null, 'Aucun avis quand l\'écriture échoue.');

        // L'EntityManager fermé par l'exception est recréé : la requête peut se poursuivre (rendu, menu des catégories).
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($em->isOpen());
        self::assertSame('moi@test.fr', $em->getRepository(User::class)->findOneBy(['email' => 'moi@test.fr'])?->getEmail());
        self::assertSame(2, $em->getRepository(User::class)->count([]));
    }

    public function testUneErreurDEnvoiDeLAvisNAnnulePasLeChangementEtEstJournalisee(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'ancien@test.fr']);
        $panne = $this->createStub(MailerInterface::class);
        $panne->method('send')->willThrowException(new TransportException('SMTP indisponible pour ancien@test.fr', 421));

        $resultat = $this->updater($panne)->update($user, $this->donnees($user->getFirstName(), $user->getLastName(), 'nouveau@test.fr'));

        self::assertSame(ProfileChange::Email, $resultat);
        self::assertNotNull($this->recharger('nouveau@test.fr'), 'Le changement est conservé.');
        $erreurs = array_filter($this->journal, static fn (array $e): bool => 'error' === $e[0]);
        self::assertCount(1, $erreurs, 'L\'échec d\'envoi est journalisé.');
        // Seuls la classe et le code de l'exception sont journalisés : ni l'exception (son message peut contenir l'adresse), ni l'adresse.
        $contexte = array_values($erreurs)[0][2];
        self::assertSame(['user', 'exception', 'code'], array_keys($contexte));
        self::assertSame(TransportException::class, $contexte['exception']);
        self::assertSame(421, $contexte['code']);
        self::assertSame($user->getId()->toRfc4122(), $contexte['user']);
        $tout = json_encode($this->journal, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ancien@test.fr', $tout);
        self::assertStringNotContainsString('nouveau@test.fr', $tout);
        self::assertStringNotContainsString('SMTP indisponible', $tout);
        self::assertStringNotContainsString('ancien@test.fr', json_encode(array_map(static fn (array $e): string => $e[1], $this->journal), \JSON_THROW_ON_ERROR));
    }
}
