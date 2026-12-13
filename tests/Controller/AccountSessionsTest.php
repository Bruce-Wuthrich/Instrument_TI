<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Sessions après modification du compte (ADR 0009) : la session courante reste connectée avec un nouvel identifiant
 * (email, mot de passe) ; les autres sessions du compte tombent ; prénom / nom ne touchent à aucune session.
 */
final class AccountSessionsTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    /** Connecte deux clients distincts au même compte, par le formulaire de connexion. @return array{KernelBrowser, KernelBrowser} */
    private function deuxSessions(string $email): array
    {
        $premier = $this->creerClient();
        $this->seConnecter($premier, $email);
        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();

        // Le second client est créé après le premier : on doit le faire vivre sans arrêter le noyau du premier avant usage.
        $second = $this->creerClient();
        $this->seConnecter($second, $email);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();

        return [$premier, $second];
    }

    private function changerLEmail(KernelBrowser $client, string $nouveau): void
    {
        self::getClient($client);
        $client->request('GET', '/fr/compte/profil');
        $client->submitForm('Enregistrer les modifications', ['profile_form[email]' => $nouveau, 'profile_form[currentPassword]' => UserFactory::DEMO_PASSWORD]);
    }

    private function changerLeMotDePasse(KernelBrowser $client): void
    {
        self::getClient($client);
        $client->request('GET', '/fr/compte/mot-de-passe');
        $client->submitForm('Changer le mot de passe', [
            'password_change_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
            'password_change_form[newPassword][first]' => $this->nouveauMotDePasse(),
            'password_change_form[newPassword][second]' => $this->nouveauMotDePasse(),
        ]);
    }

    public function testUnChangementDEmailGardeLaSessionCouranteAvecUnNouvelIdentifiantEtDeconnecteLesAutres(): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/profil');
        $avant = $this->identifiantDeSession($premier);

        $this->changerLEmail($premier, $this->courriel('nouveau'));

        self::assertResponseRedirects('/fr/compte');
        $apres = $this->identifiantDeSession($premier);
        self::assertNotSame($avant, $apres, 'L\'identifiant de session est renouvelé.');
        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('La session courante reste connectée.');

        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion', null, 'Le second client est déconnecté à sa requête suivante.');
    }

    public function testUnChangementDeMotDePasseGardeLaSessionCouranteAvecUnNouvelIdentifiantEtDeconnecteLesAutres(): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/mot-de-passe');
        $avant = $this->identifiantDeSession($premier);

        $this->changerLeMotDePasse($premier);

        self::assertResponseRedirects('/fr/compte');
        self::assertNotSame($avant, $this->identifiantDeSession($premier), 'L\'identifiant de session est renouvelé.');
        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('La session courante reste connectée.');

        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseRedirects('/fr/connexion', null, 'Le second client est déconnecté à sa requête suivante.');
    }

    public function testUnChangementDePrenomLaisseToutesLesSessionsConnectees(): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/profil');
        $avant = $this->identifiantDeSession($premier);

        $premier->submitForm('Enregistrer les modifications', ['profile_form[firstName]' => 'Élodie']);

        self::assertResponseRedirects('/fr/compte');
        self::assertSame($avant, $this->identifiantDeSession($premier));
        $premier->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();

        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('Prénom / nom : le second client reste connecté.');
    }

    public function testUnEchecDeValidationNeMigrePasLaSession(): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        [$premier, $second] = $this->deuxSessions($email);
        self::getClient($premier);
        $premier->request('GET', '/fr/compte/mot-de-passe');
        $avant = $this->identifiantDeSession($premier);

        $premier->submitForm('Changer le mot de passe', [
            'password_change_form[currentPassword]' => 'pas-le-bon',
            'password_change_form[newPassword][first]' => $this->nouveauMotDePasse(),
            'password_change_form[newPassword][second]' => $this->nouveauMotDePasse(),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($avant, $this->identifiantDeSession($premier));
        self::getClient($second);
        $second->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful();
    }

    public function testApresUnEchecDUniciteLaSessionEtLEmailRestentInchanges(): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        $autre = $this->courriel('autre');
        $this->creerUtilisateur($autre);
        $client = $this->creerClient();
        $this->seConnecter($client, $email);

        $this->changerLEmail($client, $autre);

        self::assertResponseStatusCodeSame(422);
        $client->request('GET', '/fr/compte');
        self::assertResponseIsSuccessful('La session reste valide.');
        self::assertSelectorTextContains('body', $email, 'Le compte affiche toujours l\'ancien email.');
        self::assertSame($email, $this->recharger($email)?->getEmail());
    }

    #[DataProvider('langues')]
    public function testLaSessionCouranteResteConnecteeDansChaqueLangue(string $langue): void
    {
        $email = $this->courriel();
        $this->creerUtilisateur($email);
        $client = $this->creerClient();
        $this->seConnecter($client, $email);

        $client->request('GET', $this->chemin('app_account_profile', $langue));
        $client->submitForm(['fr' => 'Enregistrer les modifications', 'en' => 'Save changes', 'es' => 'Guardar los cambios', 'nl' => 'Wijzigingen opslaan'][$langue], [
            'profile_form[email]' => $this->courriel('nouveau'),
            'profile_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
        ]);

        self::assertResponseRedirects($this->chemin('app_account', $langue));
        $client->request('GET', $this->chemin('app_account', $langue));
        self::assertResponseIsSuccessful();
    }
}
