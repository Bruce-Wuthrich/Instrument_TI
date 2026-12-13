<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\User;
use App\Factory\OrderFactory;
use App\Factory\UserFactory;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/** Utilisateurs du back-office : édition (identité, rôles), garde-fous sur soi-même et sur les commandes. */
final class UserCrudTest extends AbstractAdminTestCase
{
    private function roles(User $user): array
    {
        return json_decode((string) $this->sql('SELECT roles FROM user WHERE id = ?', [$user->getId()->toBinary()]), true, flags: JSON_THROW_ON_ERROR);
    }

    private function existe(User $user): bool
    {
        return 1 === (int) $this->sql('SELECT COUNT(*) FROM user WHERE id = ?', [$user->getId()->toBinary()]);
    }

    private function urlEdition(User $user): string
    {
        return '/admin/user/'.$this->uuid($user).'/edit';
    }

    public function testLaListeAffichePrenomNomEtEmail(): void
    {
        UserFactory::createOne(['email' => 'liste@utilisateurs.test', 'firstName' => 'Ludovic', 'lastName' => 'Dupont']);

        $this->client->request('GET', '/admin/user');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'liste@utilisateurs.test');
        self::assertSelectorTextContains('table', 'Ludovic');
        self::assertSelectorTextContains('table', 'Dupont');
    }

    public function testEditionDuPrenomDuNomEtDeLEmail(): void
    {
        $user = UserFactory::createOne(['email' => 'avant@user.test', 'firstName' => 'Avant', 'lastName' => 'Ancien']);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'apres@user.test', 'firstName' => 'Après', 'lastName' => 'Nouveau']);

        self::assertResponseRedirects();
        $ligne = $this->em()->getConnection()->fetchAssociative('SELECT email, first_name, last_name FROM user WHERE id = ?', [$user->getId()->toBinary()]);
        self::assertSame(['email' => 'apres@user.test', 'first_name' => 'Après', 'last_name' => 'Nouveau'], $ligne);
    }

    private function nombreDeDemandesDeReinitialisation(): int
    {
        return (int) $this->sql('SELECT COUNT(*) FROM reset_password_request');
    }

    /** Audit P1 : une demande de réinitialisation en cours ne survit pas à un changement d'email par l'administrateur. */
    public function testLeChangementDEmailInvalideLesDemandesDeReinitialisationEnCours(): void
    {
        $user = UserFactory::createOne(['email' => 'avant-reset@user.test']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $jeton = $helper->generateResetToken($user)->getToken();
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation());
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'apres-reset@user.test']);

        self::assertResponseRedirects();
        self::assertSame(0, $this->nombreDeDemandesDeReinitialisation());
        try {
            $helper->validateTokenAndFetchUser($jeton);
            self::fail('Le lien envoyé à l\'ancienne adresse doit être refusé.');
        } catch (ResetPasswordExceptionInterface) {
            $this->addToAssertionCount(1);
        }
    }

    public function testUnChangementDeCasseDeLEmailNInvalidePasLesDemandes(): void
    {
        $user = UserFactory::createOne(['email' => 'casse@user.test']);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'CASSE@user.test']);

        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation());
    }

    public function testLEmailEnregistreParLAdministrateurEstNormaliseEnBase(): void
    {
        $user = UserFactory::createOne(['email' => 'avant-norm@user.test']);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => ' Apres.Norm@USER.Test ']);

        self::assertResponseRedirects();
        self::assertSame('apres.norm@user.test', $this->sql('SELECT email FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testUnEmailEnCasseMixteSeulementNormaliseEtDejaPrisEstRefuse(): void
    {
        UserFactory::createOne(['email' => 'deja-pris@user.test']);
        $user = UserFactory::createOne(['email' => 'libre-norm@user.test']);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'Deja-Pris@USER.test']);

        self::assertSame('libre-norm@user.test', $this->sql('SELECT email FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testUnEmailBrutRenduEnMinusculesParLAdministrateurNInvalidePasLesDemandes(): void
    {
        $user = UserFactory::createOne(['email' => 'Brut-Reset@User.test']);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'brut-reset@user.test']);

        self::assertResponseRedirects();
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation(), 'Seule la casse change : ce n\'est pas un changement d\'adresse.');
        self::assertSame('brut-reset@user.test', $this->sql('SELECT email FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testLeChangementDEmailAvecRetraitDuRoleAdminInvalideAussiLesDemandes(): void
    {
        $autre = UserFactory::new()->admin()->create(['email' => 'autre-admin@user.test']);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($autre);
        $page = $this->client->request('GET', $this->urlEdition($autre));

        $this->soumettre($page, 'User', ['email' => 'ex-admin@user.test', 'roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseRedirects();
        self::assertNotContains('ROLE_ADMIN', $this->roles($autre));
        self::assertSame(0, $this->nombreDeDemandesDeReinitialisation());
    }

    public function testModifierUnAutreChampConserveLesDemandesDeReinitialisation(): void
    {
        $user = UserFactory::createOne(['email' => 'inchange@user.test']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $jeton = $helper->generateResetToken($user)->getToken();
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['firstName' => 'Prénom modifié']);

        self::assertResponseRedirects();
        self::assertSame(1, $this->nombreDeDemandesDeReinitialisation());
        self::assertSame($user->getId()->toRfc4122(), $helper->validateTokenAndFetchUser($jeton)->getId()->toRfc4122());
    }

    public function testEmailDejaUtiliseEstRefuse(): void
    {
        UserFactory::createOne(['email' => 'pris@user.test']);
        $user = UserFactory::createOne(['email' => 'libre@user.test']);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'pris@user.test']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('libre@user.test', $this->sql('SELECT email FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testEmailInvalideEtChampsVidesSontRefuses(): void
    {
        $user = UserFactory::createOne(['email' => 'valide@user.test', 'firstName' => 'Anne', 'lastName' => 'Martin']);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['email' => 'pas-un-email', 'firstName' => '', 'lastName' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['email' => 'valide@user.test', 'first_name' => 'Anne', 'last_name' => 'Martin'], $this->em()->getConnection()->fetchAssociative('SELECT email, first_name, last_name FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testPromotionEnAdministrateur(): void
    {
        $user = UserFactory::createOne();
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER', 'ROLE_ADMIN']], remplacer: ['roles']);

        self::assertResponseRedirects();
        self::assertContains('ROLE_ADMIN', $this->roles($user));
    }

    public function testRetraitDuRoleAdminAUnAutreAdministrateur(): void
    {
        $autre = UserFactory::new()->admin()->create();
        $page = $this->client->request('GET', $this->urlEdition($autre));

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseRedirects();
        self::assertNotContains('ROLE_ADMIN', $this->roles($autre));
    }

    public function testUnAdministrateurNePeutPasSeRetirerLeRoleAdmin(): void
    {
        $page = $this->client->request('GET', $this->urlEdition($this->admin));

        $this->soumettre($page, 'User', ['roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Vous ne pouvez pas retirer votre propre rôle administrateur.');
        self::assertContains('ROLE_ADMIN', $this->roles($this->admin), 'Le rôle administrateur doit être conservé.');
        // Le back-office reste accessible.
        $this->client->request('GET', '/admin/user');
        self::assertResponseIsSuccessful();
    }

    public function testUnAdministrateurPeutModifierSonPropreNomEnGardantSonRole(): void
    {
        $page = $this->client->request('GET', $this->urlEdition($this->admin));

        $this->soumettre($page, 'User', ['firstName' => 'Nouveau prénom']);

        self::assertResponseRedirects();
        self::assertSame('Nouveau prénom', $this->sql('SELECT first_name FROM user WHERE id = ?', [$this->admin->getId()->toBinary()]));
        self::assertContains('ROLE_ADMIN', $this->roles($this->admin));
    }

    public function testAucunChampMotDePasseDansLeFormulaireNiLesPages(): void
    {
        $user = UserFactory::createOne(['email' => 'secret@user.test']);
        $hash = (string) $this->sql('SELECT password FROM user WHERE id = ?', [$user->getId()->toBinary()]);
        self::assertNotSame('', $hash, 'Pré-condition : un hash existe en base.');

        $edition = $this->client->request('GET', $this->urlEdition($user));
        self::assertCount(0, $edition->filter('input[type="password"], [name*="assword"]'), 'Aucun champ mot de passe ne doit exister.');
        self::assertStringNotContainsString($hash, (string) $this->client->getResponse()->getContent(), 'Le hash ne doit pas figurer dans le formulaire.');

        foreach (['/admin/user', '/admin/user/'.$this->uuid($user)] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString($hash, (string) $this->client->getResponse()->getContent(), 'Le hash ne doit pas figurer sur '.$url);
            self::assertStringNotContainsString('$2y$', (string) $this->client->getResponse()->getContent());
            self::assertStringNotContainsString('$argon', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testEditionNeModifiePasLeMotDePasse(): void
    {
        $user = UserFactory::createOne();
        $hash = $this->sql('SELECT password FROM user WHERE id = ?', [$user->getId()->toBinary()]);
        $page = $this->client->request('GET', $this->urlEdition($user));

        $this->soumettre($page, 'User', ['firstName' => 'Changé', 'password' => 'injecte', 'plainPassword' => 'injecte']);

        self::assertSame($hash, $this->sql('SELECT password FROM user WHERE id = ?', [$user->getId()->toBinary()]));
    }

    public function testSuppressionDeSoiMemeEstRefusee(): void
    {
        $jetonSource = UserFactory::createOne(); // fournit une ligne supprimable : le jeton CSRF figure sur la page d'index

        $this->supprimer('/admin/user', '/admin/user/'.$this->uuid($this->admin).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Vous ne pouvez pas supprimer votre propre compte.');
        self::assertTrue($this->existe($this->admin), 'Le compte courant ne doit pas être supprimé.');
        self::assertTrue($this->existe($jetonSource));
    }

    public function testSuppressionDUnCompteAyantDesCommandesEstRefuseeSansErreur500(): void
    {
        $client = UserFactory::createOne(['email' => 'acheteur@user.test']);
        OrderFactory::createOne(['customer' => $client]);
        UserFactory::createOne(); // ligne supprimable pour le jeton

        $this->supprimer('/admin/user', '/admin/user/'.$this->uuid($client).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Suppression refusée : ce compte a des commandes.');
        self::assertTrue($this->existe($client));
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM orders'), 'La commande doit être conservée.');
    }

    public function testSuppressionDUnCompteSansCommande(): void
    {
        $user = UserFactory::createOne(['email' => 'partant@user.test']);

        $this->supprimer('/admin/user', '/admin/user/'.$this->uuid($user).'/delete');

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Utilisateur supprimé.');
        self::assertFalse($this->existe($user));
        self::assertTrue($this->existe($this->admin));
    }

    public function testSuppressionAvecJetonInvalideNeSupprimeRien(): void
    {
        $user = UserFactory::createOne();

        $this->client->request('POST', '/admin/user/'.$this->uuid($user).'/delete', ['token' => 'falsifie']);

        self::assertTrue($this->existe($user));
    }

    public function testLeBoutonSupprimerNEstPasProposePourSoiNiPourUnCompteAvecCommandes(): void
    {
        $acheteur = UserFactory::createOne(['email' => 'avec-commande@user.test']);
        OrderFactory::createOne(['customer' => $acheteur]);
        UserFactory::createOne(['email' => 'sans-commande@user.test']);

        $crawler = $this->client->request('GET', '/admin/user');

        $lignes = [];
        $crawler->filter('table tbody tr')->each(static function ($tr) use (&$lignes): void {
            $lignes[$tr->filter('td')->eq(0)->text().'|'.$tr->text()] = $tr->filter('a.action-delete')->count();
        });
        $parEmail = [];
        foreach ($lignes as $cle => $nb) {
            foreach (['admin@bo.test', 'avec-commande@user.test', 'sans-commande@user.test'] as $email) {
                if (str_contains($cle, $email)) {
                    $parEmail[$email] = $nb;
                }
            }
        }
        ksort($parEmail); // l'ordre des lignes de la liste n'est pas garanti
        self::assertSame(['admin@bo.test' => 0, 'avec-commande@user.test' => 0, 'sans-commande@user.test' => 1], $parEmail);
    }

    public function testCreationDUtilisateurEstInterdite(): void
    {
        $this->client->request('POST', '/admin/user/new', ['User' => ['email' => 'nouveau@user.test']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, (int) $this->sql('SELECT COUNT(*) FROM user'), 'Seul l\'administrateur de test existe.');
    }
}
