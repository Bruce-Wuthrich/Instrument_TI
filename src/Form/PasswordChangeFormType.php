<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\Account\PasswordChangeData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<PasswordChangeData> */
final class PasswordChangeFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // PasswordType ne réaffiche jamais la valeur (always_empty par défaut).
        $builder
            ->add('currentPassword', PasswordType::class, [
                'label' => 'form.current_password',
                'attr' => ['autocomplete' => 'current-password'],
            ])
            ->add('newPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'first_options' => [
                    'label' => 'form.password_new',
                    'help' => 'password_change.help',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'second_options' => ['label' => 'form.password_confirm', 'attr' => ['autocomplete' => 'new-password']],
                'invalid_message' => 'validation.password_mismatch',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PasswordChangeData::class]);
    }
}
