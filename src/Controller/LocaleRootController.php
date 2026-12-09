<?php

declare(strict_types=1);

namespace App\Controller;

use App\I18n\Locales;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Racine « / » : redirige (302) vers l'accueil dans la langue préférée du navigateur, français par défaut. */
final class LocaleRootController extends AbstractController
{
    #[Route('/', name: 'app_root', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request): Response
    {
        $locale = $request->getPreferredLanguage(Locales::SUPPORTED) ?? Locales::DEFAULT;

        // Cible construite par le routeur (jamais à partir d'une valeur saisie) : pas de redirection ouverte.
        $response = new RedirectResponse($this->generateUrl('app_home', ['_locale' => $locale]), Response::HTTP_FOUND);
        $response->setVary(['Accept-Language']);

        return $response;
    }
}
