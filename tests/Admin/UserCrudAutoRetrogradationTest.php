<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Controller\Admin\UserCrudController;
use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Non-régression : une auto-rétrogradation refusée accompagnée d'un changement d'email ne laisse aucune valeur
 * non enregistrée sur l'entité gérée, qui est aussi l'utilisateur du jeton (sinon la session est sérialisée avec
 * l'email soumis et l'administrateur est déconnecté à la requête suivante).
 */
final class UserCrudAutoRetrogradationTest extends AbstractAdminTestCase
{
    private const EMAIL_ORIGINAL = 'admin@bo.test';
    private const EMAIL_SOUMIS = '  Pirate@Bo.Test ';

    /** @return list<string> */
    private function rolesEnBase(): array
    {
        return json_decode((string) $this->sql('SELECT roles FROM user WHERE id = ?', [$this->admin->getId()->toBinary()]), true, flags: JSON_THROW_ON_ERROR);
    }

    private function emailEnBase(): string
    {
        return (string) $this->sql('SELECT email FROM user WHERE id = ?', [$this->admin->getId()->toBinary()]);
    }

    private function utilisateurDuJeton(): ?User
    {
        $user = self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();

        return $user instanceof User ? $user : null;
    }

    /** Chemin réel : la contrainte du formulaire refuse (422) après qu'EasyAdmin a écrit la saisie sur l'entité. */
    public function testRefusParLeFormulaireConserveLEmailOriginalEnBaseDansLeJetonEtALaRequeteSuivante(): void
    {
        $page = $this->client->request('GET', '/admin/user/'.$this->uuid($this->admin).'/edit');

        $this->soumettre($page, 'User', ['email' => self::EMAIL_SOUMIS, 'roles' => ['ROLE_USER']], remplacer: ['roles']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Vous ne pouvez pas retirer votre propre rôle administrateur.');
        // Le formulaire réaffiché garde la saisie de l'administrateur (rognée par l'option `trim` du formulaire).
        self::assertSame(trim(self::EMAIL_SOUMIS), $this->client->getCrawler()->filter('input[name="User[email]"]')->attr('value'));

        // Base inchangée.
        self::assertSame(self::EMAIL_ORIGINAL, $this->emailEnBase());
        self::assertContains('ROLE_ADMIN', $this->rolesEnBase());

        // Utilisateur du jeton (sérialisé dans la session à la fin de la requête) : valeurs de la base.
        $jeton = $this->utilisateurDuJeton();
        self::assertNotNull($jeton);
        self::assertSame(self::EMAIL_ORIGINAL, $jeton->getEmail());
        self::assertContains('ROLE_ADMIN', $jeton->getRoles());

        // Requête authentifiée suivante : toujours connecté, avec l'email original.
        $this->client->request('GET', '/admin/user');
        self::assertResponseIsSuccessful();
        $jeton = $this->utilisateurDuJeton();
        self::assertNotNull($jeton, 'L\'administrateur ne doit pas être déconnecté.');
        self::assertSame(self::EMAIL_ORIGINAL, $jeton->getEmail());
        self::assertSame(self::EMAIL_ORIGINAL, $this->emailEnBase());
    }

    /** Seconde barrière de `updateEntity()` (contrainte du formulaire contournée) : l'entité est rechargée avant le retour. */
    public function testRefusParLaGardeDeUpdateEntityRestaureLEntiteEtLeJeton(): void
    {
        $container = self::getContainer();
        $em = $this->em();
        $admin = $em->find(User::class, $this->admin->getId());
        self::assertInstanceOf(User::class, $admin);

        $jeton = new UsernamePasswordToken($admin, 'main', $admin->getRoles());
        $container->get(TokenStorageInterface::class)->setToken($jeton);
        $requete = Request::create('/admin/user/'.$this->uuid($admin).'/edit', 'POST');
        $session = new Session(new MockArraySessionStorage());
        $requete->setSession($session);
        $container->get(RequestStack::class)->push($requete);

        // Valeurs soumises déjà écrites sur l'entité gérée, comme le fait le formulaire.
        $admin->setEmail(self::EMAIL_SOUMIS)->setRoles(['ROLE_USER']);

        $container->get(UserCrudController::class)->updateEntity($em, $admin);

        // Entité et utilisateur du jeton (même instance) restaurés, y compris après sérialisation de la session.
        self::assertSame(self::EMAIL_ORIGINAL, $admin->getEmail());
        self::assertContains('ROLE_ADMIN', $admin->getRoles());
        $userDuJeton = $jeton->getUser();
        self::assertInstanceOf(User::class, $userDuJeton);
        self::assertSame(self::EMAIL_ORIGINAL, $userDuJeton->getEmail());
        $restaure = unserialize(serialize($jeton))->getUser();
        self::assertInstanceOf(User::class, $restaure);
        self::assertSame(self::EMAIL_ORIGINAL, $restaure->getEmail());

        // Refus signalé, et rien n'est écrit, même par un flush ultérieur.
        self::assertNotEmpty($session->getFlashBag()->peek('danger'));
        $em->flush();
        self::assertSame(self::EMAIL_ORIGINAL, $this->emailEnBase());
        self::assertContains('ROLE_ADMIN', $this->rolesEnBase());
    }
}
