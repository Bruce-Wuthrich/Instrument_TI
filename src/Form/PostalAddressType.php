<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\Checkout\AddressData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Intl\Countries;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sous-formulaire d'adresse postale ; `allowed_countries` restreint le choix du pays (refus côté serveur).
 *
 * @extends AbstractType<AddressData>
 */
final class PostalAddressType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName', TextType::class, ['empty_data' => '', 'label' => 'form.first_name', 'attr' => ['autocomplete' => 'given-name']])
            ->add('lastName', TextType::class, ['empty_data' => '', 'label' => 'form.last_name', 'attr' => ['autocomplete' => 'family-name']])
            ->add('company', TextType::class, ['label' => 'form.company', 'required' => false, 'attr' => ['autocomplete' => 'organization']])
            ->add('street', TextType::class, ['empty_data' => '', 'label' => 'form.street', 'attr' => ['autocomplete' => 'address-line1']])
            ->add('streetComplement', TextType::class, ['label' => 'form.street_complement', 'required' => false, 'attr' => ['autocomplete' => 'address-line2']])
            ->add('postalCode', TextType::class, ['empty_data' => '', 'label' => 'form.postal_code', 'attr' => ['autocomplete' => 'postal-code']])
            ->add('city', TextType::class, ['empty_data' => '', 'label' => 'form.city', 'attr' => ['autocomplete' => 'address-level2']]);

        if (null === $options['allowed_countries']) {
            $builder->add('countryCode', CountryType::class, ['label' => 'form.country', 'preferred_choices' => ['FR']]);
        } else {
            // Noms des pays dans la langue courante (`\Locale::getDefault()`, alignée sur la requête), triés selon cette langue.
            $choices = [];
            foreach ($options['allowed_countries'] as $code) {
                $choices[Countries::getName($code)] = $code;
            }
            $collator = new \Collator(\Locale::getDefault());
            uksort($choices, static fn (string $a, string $b): int => $collator->compare($a, $b));
            $builder->add('countryCode', ChoiceType::class, [
                'label' => 'form.country',
                'choices' => $choices,
                'invalid_message' => 'validation.country_not_shipped',
            ]);
        }

        $builder->add('phone', TelType::class, ['label' => 'form.phone', 'required' => false, 'attr' => ['autocomplete' => 'tel']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AddressData::class, 'allowed_countries' => null, 'label' => false]);
        $resolver->setAllowedTypes('allowed_countries', ['null', 'string[]']);
    }
}
