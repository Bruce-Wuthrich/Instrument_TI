<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ForgotPasswordData;
use App\Dto\RegistrationData;
use App\Message\PasswordResetRequested;
use App\Security\EmailNormalizer;
use App\Service\Security\PasswordResetRequester;
use App\Service\UserRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** L'inscription et « mot de passe oublié » utilisent la même forme canonique d'email que la modification du profil. */
final class NormalisationEmailTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testLInscriptionEnregistreUnEmailNormalise(): void
    {
        self::bootKernel();
        $donnees = new RegistrationData();
        $donnees->email = '  Camille.Dupont@Exemple.TEST ';
        $donnees->firstName = ' Camille ';
        $donnees->lastName = 'Dupont';
        $donnees->plainPassword = 'Violoncelle-Stradivari-1707!';

        $user = self::getContainer()->get(UserRegistration::class)->register($donnees);

        self::assertSame('camille.dupont@exemple.test', $user->getEmail());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('camille.dupont@exemple.test', $em->getConnection()->fetchOne('SELECT email FROM user'));
    }

    public function testMotDePasseOublieEnvoieUnEmailNormaliseAuWorker(): void
    {
        $messages = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$messages): Envelope {
            $messages[] = $message;

            return new Envelope($message);
        });
        $requester = new PasswordResetRequester(
            new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'], new InMemoryStorage()),
            $bus,
            'secret-de-test',
            new EmailNormalizer(),
        );
        $donnees = new ForgotPasswordData();
        $donnees->email = '  Camille.Dupont@Exemple.TEST ';

        $requester->request($donnees, 'fr');

        self::assertCount(1, $messages);
        self::assertInstanceOf(PasswordResetRequested::class, $messages[0]);
        self::assertSame('camille.dupont@exemple.test', $messages[0]->email);
    }

    public function testLeLimiteurDeMotDePasseOublieTraiteLesVariantesDeCasseCommeUneSeuleAdresse(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));
        $requester = new PasswordResetRequester(
            new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()),
            $bus,
            'secret-de-test',
            new EmailNormalizer(),
        );
        $a = new ForgotPasswordData();
        $a->email = 'a@exemple.test';
        $b = new ForgotPasswordData();
        $b->email = ' A@Exemple.TEST ';

        $requester->request($a, 'fr');

        $this->expectException(\App\Service\Security\PasswordResetThrottledException::class);
        $requester->request($b, 'fr');
    }
}
