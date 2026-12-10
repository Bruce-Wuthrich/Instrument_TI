<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\RegistrationData;
use App\Form\RegistrationFormType;
use App\Service\EmailAlreadyUsedException;
use App\Service\UserRegistration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly UserRegistration $registration,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: ['fr' => '/inscription', 'en' => '/register', 'es' => '/registro', 'nl' => '/registreren'], name: 'app_register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $form = $this->createForm(RegistrationFormType::class, new RegistrationData());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $user = $this->registration->register($form->getData());
            } catch (EmailAlreadyUsedException $e) {
                $form->get('email')->addError(new FormError($this->translator->trans('registration.email_taken')));

                return $this->render('security/register.html.twig', ['form' => $form], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }
            $this->security->login($user, 'security.authenticator.form_login.main', 'main');
            $this->addFlash('success', $this->translator->trans('registration.welcome', ['name' => $user->getFirstName()]));

            return $this->redirectToRoute('app_account');
        }

        return $this->render('security/register.html.twig', [
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
