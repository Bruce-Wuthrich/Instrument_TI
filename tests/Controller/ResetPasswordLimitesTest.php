<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Limiteurs du parcours « mot de passe oublié » (ADR 0008, §6) : `password_reset_ip` (5 / 15 min),
 * `password_reset_email` (3 / h, par adresse hachée) et `password_reset_submit` (10 / 15 min).
 * IP et adresses aléatoires à chaque test : les compteurs, persistés dans le cache, ne se partagent pas entre exécutions.
 */
final class ResetPasswordLimitesTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    /** CSRF sans état : sans Origin ni Referer (premier appel du navigateur de test), le jeton serait refusé. */
    private const array ORIGINE = ['HTTP_ORIGIN' => 'http://localhost'];

    private function creerClient(?string $ip = null): KernelBrowser
    {
        // Plusieurs clients par test : l'ancien noyau est arrêté avant d'en démarrer un nouveau.
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->setServerParameter('REMOTE_ADDR', $ip ?? sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));

        return $client;
    }

    private function courriel(): string
    {
        return 'limite-'.bin2hex(random_bytes(6)).'@test.fr';
    }

    private function demander(KernelBrowser $client, string $email): void
    {
        $client->request('POST', '/fr/mot-de-passe-oublie', ['forgot_password_form' => ['email' => $email, '_token' => 'csrf-token']], [], self::ORIGINE);
    }

    public function testLaSixiemeDemandeDeLaMemeIpRenvoie429(): void
    {
        $client = $this->creerClient();

        for ($i = 1; $i <= 5; ++$i) {
            $this->demander($client, $this->courriel());
            self::assertResponseRedirects('/fr/mot-de-passe-oublie/email-envoye', null, 'Demande '.$i.' : acceptée.');
        }
        $this->demander($client, $this->courriel());

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertGreaterThanOrEqual(1, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorTextContains('body', 'Trop de requêtes');
    }

    public function testLeLimiteurParIpBloqueMemeUnCompteConnuSansEnvoyerDEmail(): void
    {
        $client = $this->creerClient();
        for ($i = 0; $i < 5; ++$i) {
            $this->demander($client, $this->courriel());
        }
        $user = UserFactory::createOne(['email' => $this->courriel()]);

        $this->demander($client, $user->getEmail());

        self::assertResponseStatusCodeSame(429);
        self::assertEmailCount(0);
    }

    public function testLeLimiteurParIpNeTouchePasLesAutresAdresses(): void
    {
        $client = $this->creerClient();
        for ($i = 0; $i < 6; ++$i) {
            $this->demander($client, $this->courriel());
        }
        self::assertResponseStatusCodeSame(429);

        $autre = $this->creerClient();
        $this->demander($autre, $this->courriel());

        self::assertResponseRedirects('/fr/mot-de-passe-oublie/email-envoye', null, 'Une autre IP n\'est pas limitée.');
    }

    public function testLaQuatriemeDemandeDeLaMemeAdresseRenvoie429MemePourUneAdresseInconnue(): void
    {
        $client = $this->creerClient();
        $email = $this->courriel();

        for ($i = 1; $i <= 3; ++$i) {
            $this->demander($client, $email);
            self::assertResponseRedirects('/fr/mot-de-passe-oublie/email-envoye', null, 'Demande '.$i.' : acceptée.');
        }
        $this->demander($client, $email);

        self::assertResponseStatusCodeSame(429, 'Le limiteur par adresse s\'applique aussi aux adresses inconnues (pas d\'énumération).');
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testLeLimiteurParAdresseEstIndependantDeLIpEtInsensibleALaCasse(): void
    {
        $email = $this->courriel();
        for ($i = 0; $i < 3; ++$i) {
            $this->demander($this->creerClient(), $email);
        }

        $client = $this->creerClient();
        $this->demander($client, mb_strtoupper($email));
        self::assertResponseStatusCodeSame(429, 'Même adresse depuis une autre IP et en majuscules : limitée.');

        $this->demander($client, $this->courriel());
        self::assertResponseRedirects('/fr/mot-de-passe-oublie/email-envoye', null, 'Une autre adresse n\'est pas limitée.');
    }

    public function testLaOnziemeSoumissionDeLaReinitialisationRenvoie429(): void
    {
        $client = $this->creerClient();

        for ($i = 1; $i <= 10; ++$i) {
            $client->request('POST', '/fr/reinitialiser-mot-de-passe', ['reset_password_form' => ['plainPassword' => ['first' => 'x', 'second' => 'x'], '_token' => 'csrf-token']], [], self::ORIGINE);
            self::assertResponseRedirects('/fr/mot-de-passe-oublie', null, 'Soumission '.$i.' : traitée (lien invalide).');
        }
        $client->request('POST', '/fr/reinitialiser-mot-de-passe', ['reset_password_form' => ['plainPassword' => ['first' => 'x', 'second' => 'x'], '_token' => 'csrf-token']], [], self::ORIGINE);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testLesLimiteursNeConcernentQueLesPost(): void
    {
        $client = $this->creerClient();

        for ($i = 0; $i < 12; ++$i) {
            $client->request('GET', '/fr/mot-de-passe-oublie');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/fr/reinitialiser-mot-de-passe');
            self::assertResponseRedirects('/fr/mot-de-passe-oublie');
        }
    }

    /** Audit I1 : le GET du lien (validation du jeton + ramasse-miettes) est limité à 30 par 15 min et par IP. */
    public function testLaTrenteEtUniemeConsultationDuLienRenvoie429(): void
    {
        $client = $this->creerClient();

        for ($i = 1; $i <= 30; ++$i) {
            $client->request('GET', '/fr/reinitialiser-mot-de-passe');
            self::assertResponseRedirects('/fr/mot-de-passe-oublie', null, 'Consultation '.$i.' : traitée.');
        }
        $client->request('GET', '/fr/reinitialiser-mot-de-passe');

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testLeCompteurDesConsultationsNEstPasCelDesSoumissions(): void
    {
        $client = $this->creerClient();
        for ($i = 0; $i < 31; ++$i) {
            $client->request('GET', '/fr/reinitialiser-mot-de-passe');
        }
        self::assertResponseStatusCodeSame(429);

        $client->request('POST', '/fr/reinitialiser-mot-de-passe', ['reset_password_form' => ['plainPassword' => ['first' => 'x', 'second' => 'x'], '_token' => 'csrf-token']], [], self::ORIGINE);

        self::assertResponseRedirects('/fr/mot-de-passe-oublie', null, 'Les POST ont leur propre compteur.');
    }

    public function testLesCompteursDeDemandeEtDeSoumissionSontSepares(): void
    {
        $client = $this->creerClient();
        for ($i = 0; $i < 6; ++$i) {
            $this->demander($client, $this->courriel());
        }
        self::assertResponseStatusCodeSame(429);

        $client->request('POST', '/fr/reinitialiser-mot-de-passe', ['reset_password_form' => ['plainPassword' => ['first' => 'x', 'second' => 'x'], '_token' => 'csrf-token']], [], self::ORIGINE);

        self::assertResponseRedirects('/fr/mot-de-passe-oublie', null, 'Le compteur des soumissions n\'est pas celui des demandes.');
    }
}
