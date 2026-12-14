<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Compte dont l'email a été posé en base sans normalisation (casse mixte, ex. données antérieures ou saisie directe) :
 * changer le prénom ne doit être ni un « changement d'email », ni migrer l'adresse, ni toucher aux sessions.
 */
final class AccountEmailNonNormaliseTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    private function emailBrut(): string
    {
        return 'Julien'.bin2hex(random_bytes(4)).'@Exemple.test';
    }

    /** @return array{0: \Symfony\Bundle\FrameworkBundle\KernelBrowser, 1: \Symfony\Bundle\FrameworkBundle\KernelBrowser} */
    private function deuxSessions(string $email): array
    {
        $premier = $this->creerClient();
        $this->seConnecter($premier, $email);
        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
        $second = $this->creerClient();
        $this->seConnecter($second, $email);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();

        return [$premier, $second];
    }

    private function emailEnBase(string $email): ?string
    {
        return static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT email FROM user WHERE email = ?', [$email]) ?: null;
    }

    public function testChangerSeulementLePrenomNeDemandePasLeMotDePasseNIEnvoieDAvisNIMigreLaSession(): void
    {
        $email = $this->emailBrut();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/profil');
        self::assertInputValueSame('profile_form[email]', $email, 'L\'email brut est affiché tel quel.');
        $avant = $this->identifiantDeSession($premier);

        $premier->submitForm('Enregistrer les modifications', ['profile_form[firstName]' => 'Élodie']);

        self::assertResponseRedirects('/fr/compte', null, 'Pas de 422 « mot de passe actuel obligatoire ».');
        self::assertEmailCount(0, null, 'Pas d\'avis « adresse modifiée ».');
        self::assertSame($avant, $this->identifiantDeSession($premier), 'La session n\'est pas migrée.');
        self::assertSame('Élodie', $this->recharger($email)->getFirstName());
        self::assertSame($email, $this->emailEnBase($email), 'L\'email brut n\'est pas migré en base.');
        self::assertNotNull($this->emailEnBase($email));

        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('Le second client reste connecté.');
    }

    public function testSaisirLEmailNormaliseDUnEmailBrutNEstPasUnChangement(): void
    {
        $email = $this->emailBrut();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/profil');

        $premier->submitForm('Enregistrer les modifications', [
            'profile_form[email]' => mb_strtolower($email),
            'profile_form[firstName]' => 'Élodie',
        ]);

        self::assertResponseRedirects('/fr/compte');
        self::assertEmailCount(0);
        self::assertSame($email, $this->emailEnBase($email), 'Un simple changement de casse ne réécrit pas l\'email.');
        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
    }

    public function testChangerVraimentLEmailDUnCompteBrutExigeLeMotDePasseEtNormalise(): void
    {
        $email = $this->emailBrut();
        $this->creerUtilisateur($email);
        $client = $this->creerClient();
        $this->seConnecter($client, $email);
        $client->request('GET', '/fr/compte/profil');
        $nouveau = '  '.mb_strtoupper($this->courriel('nouveau')).' ';

        $client->submitForm('Enregistrer les modifications', ['profile_form[email]' => $nouveau]);
        self::assertResponseStatusCodeSame(422, 'Un vrai changement d\'email exige le mot de passe actuel.');

        $client->submitForm('Enregistrer les modifications', ['profile_form[email]' => $nouveau, 'profile_form[currentPassword]' => UserFactory::DEMO_PASSWORD]);

        self::assertResponseRedirects('/fr/compte');
        self::assertEmailCount(1);
        self::assertNotNull($this->emailEnBase(mb_strtolower(trim($nouveau))), 'Le nouvel email est enregistré normalisé.');
    }
}
