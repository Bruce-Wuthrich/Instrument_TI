<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Limiteur `account_update` (ADR 0009) : 5 POST par 15 minutes, par utilisateur ET par page, toutes soumissions comptées.
 * Les clés contiennent l'UUID de l'utilisateur, neuf à chaque test : les compteurs (persistés dans le cache) ne se
 * partagent pas entre tests ni entre exécutions, aucune réinitialisation n'est nécessaire.
 */
final class AccountLimitesTest extends WebTestCase
{
    use CompteTestTrait;
    use Factories;
    use ResetDatabase;

    /** Soumission invalide (jeton CSRF absent) : renvoie 422, mais compte dans le limiteur. */
    private function poster(KernelBrowser $client, string $chemin): void
    {
        // Le formulaire doit être « soumis » pour répondre 422 (sinon il serait simplement réaffiché en 200).
        $champs = str_contains($chemin, 'profil')
            ? ['profile_form' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@test.fr', '_token' => 'jeton-invalide']]
            : ['password_change_form' => ['_token' => 'jeton-invalide']];
        $client->request('POST', $chemin, $champs, [], $this->origine());
    }

    private function epuiserLaPage(KernelBrowser $client, string $chemin): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->poster($client, $chemin);
            self::assertResponseStatusCodeSame(422, 'POST '.$i.' : accepté par le limiteur (formulaire invalide).');
        }
    }

    public function testLaSixiemeSoumissionDuProfilRenvoie429AvecRetryAfterEtSansEcriture(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $client->request('GET', '/fr/compte/profil');
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form(['profile_form[firstName]' => 'Pirate']);
        $this->epuiserLaPage($client, '/fr/compte/profil');

        $client->submit($formulaire);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSelectorTextContains('body', 'Trop de requêtes');
        self::assertSame('Camille', $this->recharger($email)->getFirstName(), 'Aucune écriture quand le limiteur refuse.');
    }

    public function testLaSixiemeSoumissionDuMotDePasseRenvoie429SansEcriture(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();
        $client->loginUser($this->creerUtilisateur($email));
        $client->request('GET', '/fr/compte/mot-de-passe');
        $formulaire = $client->getCrawler()->filter('section.auth-card form')->form([
            'password_change_form[currentPassword]' => UserFactory::DEMO_PASSWORD,
            'password_change_form[newPassword][first]' => $this->nouveauMotDePasse(),
            'password_change_form[newPassword][second]' => $this->nouveauMotDePasse(),
        ]);
        $this->epuiserLaPage($client, '/fr/compte/mot-de-passe');

        $client->submit($formulaire);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertTrue($this->motDePasseValide($email, UserFactory::DEMO_PASSWORD), 'Mot de passe inchangé.');
        self::assertEmailCount(0);
    }

    public function testLesClesDuLimiteurSontSepareesParPage(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());
        $this->epuiserLaPage($client, '/fr/compte/profil');
        $this->poster($client, '/fr/compte/profil');
        self::assertResponseStatusCodeSame(429);

        $this->poster($client, '/fr/compte/mot-de-passe');

        self::assertResponseStatusCodeSame(422, 'La page mot de passe a son propre compteur.');
    }

    public function testLesPostDUnAutreUtilisateurNeComptentPas(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());
        $this->epuiserLaPage($client, '/fr/compte/profil');
        $this->poster($client, '/fr/compte/profil');
        self::assertResponseStatusCodeSame(429);

        // Même IP, autre utilisateur : le compteur est par utilisateur.
        $client->loginUser($this->creerUtilisateur());
        $this->poster($client, '/fr/compte/profil');

        self::assertResponseStatusCodeSame(422);
    }

    public function testLesGetNeComptentPasDansLeLimiteur(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        for ($i = 0; $i < 12; ++$i) {
            $client->request('GET', '/fr/compte/profil');
            self::assertResponseStatusCodeSame(200);
        }
        $this->poster($client, '/fr/compte/profil');

        self::assertResponseStatusCodeSame(422);
    }

    public function testLeLimiteurNeConcerneQueLesRoutesDeModificationDuCompte(): void
    {
        $client = $this->creerClient();
        $client->loginUser($this->creerUtilisateur());

        for ($i = 0; $i < 8; ++$i) {
            $client->request('GET', '/fr/compte');
            self::assertResponseStatusCodeSame(200);
        }
    }

    public function testUnAnonymeEstRedirigeSansConsommerDeJeton(): void
    {
        $client = $this->creerClient();

        for ($i = 0; $i < 8; ++$i) {
            $this->poster($client, '/fr/compte/profil');
            self::assertResponseRedirects('/fr/connexion');
        }
    }
}
