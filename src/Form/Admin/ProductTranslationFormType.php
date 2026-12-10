<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Form\Admin\Model\ProductTranslationInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Onglet de langue d'un produit : nom, description, provenance (tous facultatifs tant que l'onglet reste vide).
 *
 * @extends AbstractType<ProductTranslationInput>
 */
final class ProductTranslationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Nom', 'required' => false])
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false, 'attr' => ['rows' => 6]])
            ->add('provenance', TextType::class, ['label' => 'Provenance', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => ProductTranslationInput::class,
                'label' => false,
                'required' => false,
                'error_bubbling' => false,
            ])
            ->setRequired('locale')
            ->setAllowedValues('locale', ['en', 'es', 'nl']);
    }
}
