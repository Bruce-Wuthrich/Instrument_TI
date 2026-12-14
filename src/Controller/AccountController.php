<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Account\PasswordChangeData;
use App\Dto\Account\ProfileData;
use App\Entity\User;
use App\Form\PasswordChangeFormType;
use App\Form\ProfileFormType;
use App\Repository\OrderRepository;
use App\Service\Account\PasswordChanger;
use App\Service\Account\ProfileChange;
use App\Service\Account\ProfileUpdater;
use App\Service\EmailAlreadyUsedException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
final class AccountController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProfileUpdater $profileUpdater,
        private readonly PasswordChanger $passwordChanger,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: ['fr' => '/compte', 'en' => '/account', 'es' => '/cuenta', 'nl' => '/account'], name: 'app_account', methods: ['GET'])]
    public function index(#[CurrentUser] User $user): Response
    {
        return $this->render('account/index.html.twig', ['orders' => $this->orders->findForCustomer($user)]);
    }

    #[Route(path: ['fr' => '/compte/profil', 'en' => '/account/profile', 'es' => '/cuenta/perfil', 'nl' => '/account/profiel'], name: 'app_account_profile', methods: ['GET', 'POST'])]
    public function profile(Request $request, #[CurrentUser] User $user): Response
    {
        $form = $this->createForm(ProfileFormType::class, ProfileData::fromUser($user), ['current_email' => $user->getEmail()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $change = $this->profileUpdater->update($user, $form->getData());
            } catch (EmailAlreadyUsedException) {
                $form->get('email')->addError(new FormError($this->translator->trans('validation.email_taken', [], 'validators')));

                return $this->render('account/profile.html.twig', ['form' => $form], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            if (ProfileChange::Email === $change) {
                // Nouvel identifiant de session ; l'utilisateur reste connecté, les autres sessions tombent.
                $request->getSession()->migrate(true);
            }
            $this->addFlash(
                ProfileChange::None === $change ? 'info' : 'success',
                $this->translator->trans(ProfileChange::None === $change ? 'profile.no_change' : 'profile.success'),
            );

            return $this->redirectToRoute('app_account');
        }

        return $this->render('account/profile.html.twig', ['form' => $form], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route(path: ['fr' => '/compte/mot-de-passe', 'en' => '/account/password', 'es' => '/cuenta/contrasena', 'nl' => '/account/wachtwoord'], name: 'app_account_password', methods: ['GET', 'POST'])]
    public function password(Request $request, #[CurrentUser] User $user): Response
    {
        $form = $this->createForm(PasswordChangeFormType::class, new PasswordChangeData());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            // Garanti par la validation (StrongPassword) : jamais nul ici.
            \assert(null !== $data->newPassword);

            $this->passwordChanger->change($user, $data->newPassword);
            $request->getSession()->migrate(true);
            $this->addFlash('success', $this->translator->trans('password_change.success'));

            return $this->redirectToRoute('app_account');
        }

        return $this->render('account/password.html.twig', ['form' => $form], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
