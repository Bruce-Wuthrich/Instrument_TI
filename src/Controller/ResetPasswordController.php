<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ForgotPasswordData;
use App\Dto\ResetPasswordData;
use App\Form\ForgotPasswordFormType;
use App\Form\ResetPasswordFormType;
use App\I18n\CurrentLocale;
use App\Service\Security\InvalidPasswordResetLinkException;
use App\Service\Security\PasswordResetRequester;
use App\Service\Security\PasswordResetter;
use App\Service\Security\PasswordResetThrottledException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Parcours public « mot de passe oublié » (ADR 0008). Contrôleur maigre : formulaires, session, redirections.
 * Pages publiques : aucun préfixe protégé par l'`access_control` ; réponses en `Cache-Control: no-store`.
 */
final class ResetPasswordController extends AbstractController
{
    /** Clé de session du jeton (le jeton quitte l'URL dès la première requête). */
    public const string SESSION_TOKEN = 'reset_password_token';

    /** Longueur publique du jeton du bundle : 40 caractères ; au-delà de cette borne, jeton jamais stocké. */
    private const int MAX_TOKEN_LENGTH = 64;

    public function __construct(
        private readonly PasswordResetRequester $requester,
        private readonly PasswordResetter $resetter,
        private readonly ResetPasswordHelperInterface $helper,
        private readonly CurrentLocale $currentLocale,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: ['fr' => '/mot-de-passe-oublie', 'en' => '/forgot-password', 'es' => '/contrasena-olvidada', 'nl' => '/wachtwoord-vergeten'],
        name: 'app_forgot_password_request',
        methods: ['GET', 'POST'],
    )]
    public function request(Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->noStore($this->redirectToRoute('app_home'));
        }

        $form = $this->createForm(ForgotPasswordFormType::class, new ForgotPasswordData());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->requester->request($form->getData(), $this->currentLocale->get());
            } catch (PasswordResetThrottledException $e) {
                return $this->noStore($this->render('rate_limit/too_many_requests.html.twig', [], new Response(
                    status: Response::HTTP_TOO_MANY_REQUESTS,
                    headers: ['Retry-After' => (string) $e->retryAfterInSeconds],
                )));
            }

            // Toujours la même réponse, que le compte existe ou non.
            return $this->noStore($this->redirectToRoute('app_forgot_password_check_email'));
        }

        return $this->noStore($this->render('security/forgot_password_request.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }

    #[Route(
        path: [
            'fr' => '/mot-de-passe-oublie/email-envoye',
            'en' => '/forgot-password/check-email',
            'es' => '/contrasena-olvidada/correo-enviado',
            'nl' => '/wachtwoord-vergeten/email-verzonden',
        ],
        name: 'app_forgot_password_check_email',
        methods: ['GET'],
    )]
    public function checkEmail(): Response
    {
        if (null !== $this->getUser()) {
            return $this->noStore($this->redirectToRoute('app_home'));
        }

        $lifetime = $this->helper->getTokenLifetime();
        $inHours = 0 === $lifetime % 3600;

        return $this->noStore($this->render('security/forgot_password_check_email.html.twig', [
            'validity_unit' => $inHours ? 'hours' : 'minutes',
            'validity_count' => $inHours ? intdiv($lifetime, 3600) : max(1, intdiv($lifetime, 60)),
        ]));
    }

    #[Route(
        path: [
            'fr' => '/reinitialiser-mot-de-passe/{token?}',
            'en' => '/reset-password/{token?}',
            'es' => '/restablecer-contrasena/{token?}',
            'nl' => '/wachtwoord-herstellen/{token?}',
        ],
        name: 'app_reset_password',
        methods: ['GET', 'POST'],
    )]
    public function reset(Request $request, ?string $token = null): Response
    {
        if (null !== $this->getUser()) {
            return $this->noStore($this->redirectToRoute('app_home'));
        }

        $session = $request->getSession();

        // Jeton dans l'URL : mis en session puis retiré de la barre d'adresse. `Referrer-Policy: no-referrer` sur cette
        // réponse : l'URL portant le jeton n'est jamais transmise en Referer, quelle que soit la politique globale.
        if (null !== $token) {
            if (\strlen($token) > self::MAX_TOKEN_LENGTH) {
                $session->remove(self::SESSION_TOKEN);
            } else {
                $session->set(self::SESSION_TOKEN, $token);
            }

            $response = $this->noStore($this->redirectToRoute('app_reset_password'));
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        }

        $storedToken = $session->get(self::SESSION_TOKEN);
        if (!\is_string($storedToken) || '' === $storedToken) {
            return $this->invalidLink($session);
        }

        try {
            $this->helper->validateTokenAndFetchUser($storedToken);
        } catch (ResetPasswordExceptionInterface) {
            return $this->invalidLink($session);
        }

        $form = $this->createForm(ResetPasswordFormType::class, new ResetPasswordData());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            // Garanti par la validation (NotBlank) : jamais nul ici.
            \assert($data instanceof ResetPasswordData && null !== $data->plainPassword);

            try {
                $this->resetter->reset($storedToken, $data->plainPassword, $this->currentLocale->get());
            } catch (InvalidPasswordResetLinkException) {
                return $this->invalidLink($session);
            }

            $session->remove(self::SESSION_TOKEN);
            // Nouvel identifiant de session après un changement de mot de passe.
            $session->migrate(true);
            $this->addFlash('success', $this->translator->trans('security.reset_password.success'));

            return $this->noStore($this->redirectToRoute('app_login'));
        }

        return $this->noStore($this->render('security/reset_password.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }

    /** Message unique, quelle que soit la cause (jeton absent, mal formé, inconnu, expiré, utilisé). */
    private function invalidLink(SessionInterface $session): Response
    {
        $session->remove(self::SESSION_TOKEN);
        $this->addFlash('error', $this->translator->trans('security.reset_password.invalid_link'));

        return $this->noStore($this->redirectToRoute('app_forgot_password_request'));
    }

    private function noStore(Response $response): Response
    {
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
