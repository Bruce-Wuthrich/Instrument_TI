<?php

declare(strict_types=1);

namespace App\Tests\Service\Security;

use App\Factory\UserFactory;
use App\Service\Security\PasswordChangedMailer;
use App\Service\Security\PasswordResetMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Emails « lien de réinitialisation » et « mot de passe modifié » : langue, sujet, lien absolu (ADR 0008, §5). */
final class PasswordMailersTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function langues(): iterable
    {
        yield 'fr' => ['fr', 'Réinitialisation de votre mot de passe', 'Votre mot de passe a été modifié', '/fr/reinitialiser-mot-de-passe/'];
        yield 'en' => ['en', 'Reset your password', 'Your password has been changed', '/en/reset-password/'];
        yield 'es' => ['es', 'Restablecimiento de su contraseña', 'Su contraseña ha sido modificada', '/es/restablecer-contrasena/'];
        yield 'nl' => ['nl', 'Uw wachtwoord herstellen', 'Uw wachtwoord is gewijzigd', '/nl/wachtwoord-herstellen/'];
    }

    #[DataProvider('langues')]
    public function testLEmailDeReinitialisationEstDansLaLangue(string $langue, string $sujet, string $sujetConfirmation, string $cheminLien): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr', 'firstName' => 'Camille', 'lastName' => 'Dupont']);
        $jeton = new ResetPasswordToken('JETON1234567890ABCDEFJETON1234567890ABCD', new \DateTimeImmutable('+1 hour'), time());

        self::getContainer()->get(PasswordResetMailer::class)->send($user, $jeton, $langue);

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame($sujet, $message->getSubject());
        self::assertSame($langue, $message->getLocale());
        self::assertSame('a@test.fr', $message->getTo()[0]->getAddress());
        self::assertSame('Camille Dupont', $message->getTo()[0]->getName());
        $html = (string) $message->getHtmlBody();
        self::assertStringContainsString('<html lang="'.$langue.'">', $html);
        self::assertStringContainsString('href="http://localhost:8000'.$cheminLien.'JETON1234567890ABCDEFJETON1234567890ABCD"', $html, 'Lien absolu fondé sur DEFAULT_URI.');
        self::assertStringContainsString('Camille', $html);
    }

    #[DataProvider('langues')]
    public function testLEmailMotDePasseModifieEstDansLaLangue(string $langue, string $sujetDemande, string $sujet, string $cheminLien): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'b@test.fr', 'firstName' => 'Louise']);

        self::getContainer()->get(PasswordChangedMailer::class)->send($user, $langue);

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);
        self::assertSame($sujet, $message->getSubject());
        self::assertSame($langue, $message->getLocale());
        $html = (string) $message->getHtmlBody();
        self::assertStringContainsString('<html lang="'.$langue.'">', $html);
        self::assertMatchesRegularExpression('#href="http://localhost:8000/'.$langue.'/[^"]+"#', $html, 'Lien absolu localisé vers une nouvelle demande.');
        self::assertStringContainsString('Louise', $html);
    }
}
