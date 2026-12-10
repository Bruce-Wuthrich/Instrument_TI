<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Form\Admin\Model\CategoryTranslationInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Onglet de langue d'une catégorie : nom, slug (généré si vide), description.
 *
 * @extends AbstractType<CategoryTranslationInput>
 */
final class CategoryTranslationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $locale = $options['locale'];

        $builder
            ->add('name', TextType::class, ['label' => 'Nom', 'required' => false])
            ->add('slug', TextType::class, [
                'label' => 'Slug (URL)',
                'required' => false,
                'help' => 'Laissez vide pour le générer à partir du nom.',
            ])
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false, 'attr' => ['rows' => 4]])
            // Les enfants sont soumis avant le formulaire racine : le slug généré est donc en place avant la validation.
            ->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($locale): void {
                $input = $event->getData();
                if ($input instanceof CategoryTranslationInput) {
                    $input->generateSlugIfMissing($locale);
                }
            });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => CategoryTranslationInput::class,
                'label' => false,
                'required' => false,
                'error_bubbling' => false,
            ])
            ->setRequired('locale')
            ->setAllowedValues('locale', ['en', 'es', 'nl']);
    }
}
