<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\Account\ProfileData;
use App\Security\EmailNormalizer;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<ProfileData> */
final class ProfileFormType extends AbstractType
{
    public function __construct(private readonly EmailNormalizer $emails)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName', TextType::class, ['label' => 'form.first_name', 'empty_data' => '', 'attr' => ['autocomplete' => 'given-name']])
            ->add('lastName', TextType::class, ['label' => 'form.last_name', 'empty_data' => '', 'attr' => ['autocomplete' => 'family-name']])
            ->add('email', EmailType::class, ['label' => 'form.email', 'empty_data' => '', 'attr' => ['autocomplete' => 'email']])
            // Pas de `required` HTML : le mot de passe n'est exigé que si l'email change (groupe conditionnel).
            ->add('currentPassword', PasswordType::class, [
                'label' => 'form.current_password',
                'required' => false,
                'help' => 'profile.current_password_help',
                'attr' => ['autocomplete' => 'current-password'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('current_email');
        $resolver->setAllowedTypes('current_email', 'string');
        $resolver->setDefaults([
            'data_class' => ProfileData::class,
            // Le groupe `email_change` n'est ajouté que si l'email normalisé diffère de l'email actuel.
            'validation_groups' => function (FormInterface $form): array {
                $data = $form->getData();
                $current = $form->getConfig()->getOption('current_email');
                if ($data instanceof ProfileData && $this->emails->normalize($data->email) !== $this->emails->normalize($current)) {
                    return ['Default', ProfileData::GROUP_EMAIL_CHANGE];
                }

                return ['Default'];
            },
        ]);
    }
}
