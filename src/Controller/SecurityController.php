<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route(path: ['fr' => '/connexion', 'en' => '/login', 'es' => '/iniciar-sesion', 'nl' => '/inloggen'], name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $error = $authenticationUtils->getLastAuthenticationError();

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $error,
            'too_many_attempts' => $error instanceof TooManyLoginAttemptsAuthenticationException,
        ]);
    }

    /** Interceptée par le firewall (logout, jeton CSRF exigé) : ce corps n'est jamais exécuté. POST seulement : un GET donne 405. */
    #[Route(path: ['fr' => '/deconnexion', 'en' => '/logout', 'es' => '/cerrar-sesion', 'nl' => '/uitloggen'], name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Cette méthode est interceptée par le pare-feu.');
    }
}
