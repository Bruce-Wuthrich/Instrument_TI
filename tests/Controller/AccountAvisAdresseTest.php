<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Avis « adresse modifiée » (audit M1) : envoyé à l'ancienne adresse, avec l'adresse du support (paramètre
 * `app.support_email`) en `Reply-To` et dans le corps ; jamais de consigne « mot de passe oublié » (la personne
 * qui reçoit l'avis peut être le propriétaire légitime d'un compte dont l'email vient d'être volé).
 */
final class AccountAvisAdresseTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    private const string SUPPORT = 'support@instruments.test';

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function consignesInterdites(): iterable
    {
        yield 'fr' => ['fr', ['mot de passe oublié', 'réinitialis']];
        yield 'en' => ['en', ['forgot', 'reset']];
        yield 'es' => ['es', ['olvid', 'restablec']];
        yield 'nl' => ['nl', ['vergeten', 'herstel']];
    }

    private function envoyerAvis(string $langue): TemplatedEmail
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());
        $client->request('GET', $this->chemin('app_account_profile', $langue));
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form([
            'profile_form[email]' => $this->courriel('nouveau'),
            'profile_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
        ]);
        $client->submit($formulaire);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $message);

        return $message;
    }

    #[DataProvider('langues')]
    public function testLAvisPorteLAdresseDuSupportEnReplyToEtDansLeCorps(string $langue): void
    {
        $message = $this->envoyerAvis($langue);

        self::assertCount(1, $message->getReplyTo());
        self::assertSame(self::SUPPORT, $message->getReplyTo()[0]->getAddress(), 'Répondre à l\'avis écrit au support, pas à la boutique.');
        self::assertStringContainsString(self::SUPPORT, html_entity_decode((string) $message->getHtmlBody()), 'L\'adresse du support figure dans le corps.');
        self::assertStringContainsString(self::SUPPORT, (string) $message->getTextBody(), 'Et dans la version texte.');
        self::assertStringNotContainsString('{support_email}', (string) $message->getHtmlBody(), 'Le paramètre ICU est bien remplacé.');
    }

    #[DataProvider('consignesInterdites')]
    public function testLAvisNeDonneAucuneConsigneMotDePasseOublie(string $langue, array $motsInterdits): void
    {
        $message = $this->envoyerAvis($langue);

        $corps = mb_strtolower(html_entity_decode((string) $message->getHtmlBody()).' '.$message->getTextBody());
        foreach ($motsInterdits as $mot) {
            self::assertStringNotContainsString($mot, $corps, 'Aucune consigne « mot de passe oublié » (« '.$mot.' »).');
        }
        self::assertStringNotContainsString('href=', (string) $message->getHtmlBody(), 'Aucun lien d\'action.');
    }

    public function testLExpediteurResteLaBoutiqueEtLAdresseDuSupportEstDistincte(): void
    {
        $message = $this->envoyerAvis('fr');

        self::assertSame('boutique@instruments.test', $message->getFrom()[0]->getAddress());
        self::assertNotSame($message->getFrom()[0]->getAddress(), $message->getReplyTo()[0]->getAddress());
    }
}
