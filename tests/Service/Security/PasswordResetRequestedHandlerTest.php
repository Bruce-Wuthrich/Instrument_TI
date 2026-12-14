<?php

declare(strict_types=1);

namespace App\Tests\Service\Security;

use App\Factory\UserFactory;
use App\Message\PasswordResetRequested;
use App\MessageHandler\PasswordResetRequestedHandler;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Routing\PublicUrlGenerator;
use App\Service\Security\PasswordResetMailer;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Traitement d'une demande de réinitialisation hors requête (ADR 0008, §3). */
final class PasswordResetRequestedHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    private function nombreDeDemandes(): int
    {
        return (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request');
    }

    private function handler(?TransportInterface $mailer = null): PasswordResetRequestedHandler
    {
        $conteneur = self::getContainer();
        $helper = $conteneur->get(ResetPasswordHelperInterface::class);
        $envoi = null === $mailer
            ? $conteneur->get(PasswordResetMailer::class)
            : new PasswordResetMailer($mailer, $conteneur->get('translator'), $conteneur->get(PublicUrlGenerator::class), $helper, 'boutique@test.local');

        return new PasswordResetRequestedHandler($conteneur->get(UserRepository::class), $helper, $envoi, $conteneur->get(ResetPasswordRequestRepository::class), new NullLogger());
    }

    public function testUnUtilisateurInconnuNeDonneRienEtNeLevePasDException(): void
    {
        self::bootKernel();

        $this->handler()(new PasswordResetRequested('inconnu@test.fr', 'fr'));

        self::assertEmailCount(0);
        self::assertSame(0, $this->nombreDeDemandes(), 'Aucune demande ne doit être créée pour un compte inconnu.');
    }

    public function testUnCompteConnuRecoitUnEmailEtUneDemandeEstCreee(): void
    {
        self::bootKernel();
        UserFactory::createOne(['email' => 'connu@test.fr']);

        $this->handler()(new PasswordResetRequested('connu@test.fr', 'en'));

        self::assertEmailCount(1);
        $envoye = self::getMailerMessage();
        \assert($envoye instanceof Email);
        self::assertSame('Reset your password', $envoye->getSubject());
        self::assertSame(1, $this->nombreDeDemandes());
    }

    public function testUneDemandeTropRapprocheeNeFaitRienEtNeLevePasDException(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        self::bootKernel();
        UserFactory::createOne(['email' => 'connu@test.fr']);
        $handler = $this->handler();
        $handler(new PasswordResetRequested('connu@test.fr', 'fr'));

        $handler(new PasswordResetRequested('connu@test.fr', 'fr'));

        self::assertEmailCount(1, message: 'Le second message ne doit pas produire de nouvel email.');
        self::assertSame(1, $this->nombreDeDemandes());
    }

    public function testUnEchecDEnvoiSupprimeLaDemandeCreeeEtRelanceLException(): void
    {
        self::bootKernel();
        UserFactory::createOne(['email' => 'connu@test.fr']);
        $panne = $this->createStub(TransportInterface::class);
        $panne->method('send')->willThrowException(new TransportException('SMTP indisponible'));

        try {
            $this->handler($panne)(new PasswordResetRequested('connu@test.fr', 'fr'));
            self::fail('L\'exception d\'envoi doit être relancée pour que Messenger retente.');
        } catch (TransportException $e) {
            self::assertSame('SMTP indisponible', $e->getMessage());
        }

        self::assertSame(0, $this->nombreDeDemandes(), 'La demande créée doit être supprimée, sinon la nouvelle tentative serait bloquée par la limite de 15 min.');
    }

    public function testUnEchecDEnvoiConserveLesDemandesAnterieuresDuCompte(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'connu@test.fr']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $anterieure = $helper->generateResetToken($user);
        $selecteur = substr($anterieure->getToken(), 0, 20);
        // Au-delà de la limite de 15 min du bundle, une nouvelle demande est possible.
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:20:00'));
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $panne = $this->createStub(TransportInterface::class);
        $panne->method('send')->willThrowException(new TransportException('SMTP indisponible'));

        try {
            $this->handler($panne)(new PasswordResetRequested('connu@test.fr', 'fr'));
            self::fail('Exception attendue.');
        } catch (TransportException) {
        }

        self::assertSame(1, $this->nombreDeDemandes(), 'Seule la demande créée par ce traitement est supprimée.');
        self::assertSame(1, (int) $connexion->fetchOne('SELECT COUNT(*) FROM reset_password_request WHERE selector = ?', [$selecteur]));
    }

    public function testApresUnEchecDEnvoiLaNouvelleTentativeAboutit(): void
    {
        self::bootKernel();
        UserFactory::createOne(['email' => 'connu@test.fr']);
        $appels = 0;
        $instable = $this->createStub(TransportInterface::class);
        $instable->method('send')->willReturnCallback(static function (RawMessage $m) use (&$appels): null {
            if (1 === ++$appels) {
                throw new TransportException('SMTP indisponible');
            }

            return null;
        });
        $handler = $this->handler($instable);

        try {
            $handler(new PasswordResetRequested('connu@test.fr', 'fr'));
            self::fail('Première tentative : exception attendue.');
        } catch (TransportException) {
        }
        $handler(new PasswordResetRequested('connu@test.fr', 'fr'));

        self::assertSame(2, $appels, 'La seconde tentative doit envoyer l\'email.');
        self::assertSame(1, $this->nombreDeDemandes());
    }

    /**
     * L'email portant le jeton est envoyé directement par le transport du mailer, pas confié à Messenger :
     * aucun `SendEmailMessage` n'est distribué (il serait sérialisé, jeton compris, dans `messenger_messages`),
     * et le seul message de la file, `PasswordResetRequested`, ne contient pas le jeton une fois sérialisé.
     */
    public function testLeJetonNEstJamaisSerialiseDansLaFileMessenger(): void
    {
        self::bootKernel();
        UserFactory::createOne(['email' => 'connu@test.fr']);
        $bus = self::getContainer()->get('messenger.bus.default');
        self::assertInstanceOf(\Symfony\Component\Messenger\TraceableMessageBus::class, $bus, 'Bus tracé attendu (APP_DEBUG en test).');
        $bus->reset();
        $message = new PasswordResetRequested('connu@test.fr', 'fr');

        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);

        self::assertEmailCount(1);
        $envoye = self::getMailerMessage();
        \assert($envoye instanceof Email);
        self::assertSame(1, preg_match('#/reinitialiser-mot-de-passe/([A-Za-z0-9]{40})"#', (string) $envoye->getHtmlBody(), $m), 'Le lien doit figurer dans l\'email envoyé.');
        $jeton = $m[1];

        $distribues = array_map(static fn (array $d): object => $d['message'], $bus->getDispatchedMessages());
        self::assertSame([PasswordResetRequested::class], array_values(array_unique(array_map(get_class(...), $distribues))), 'Aucun SendEmailMessage ne doit passer par le bus.');
        self::assertSame([], array_filter($distribues, static fn (object $d): bool => $d instanceof SendEmailMessage));

        // Ce que le transport Doctrine écrirait dans messenger_messages (sérialiseur PHP par défaut).
        $corps = (new PhpSerializer())->encode(new Envelope($message, [new BusNameStamp('messenger.bus.default')]))['body'];
        self::assertStringNotContainsString($jeton, $corps);
        self::assertStringNotContainsString(substr($jeton, 0, 20), $corps, 'Ni le sélecteur.');
    }
}
