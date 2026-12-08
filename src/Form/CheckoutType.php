<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\Checkout\CheckoutData;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Formulaire de passage en caisse (CSRF actif par défaut). */
/** @extends AbstractType<CheckoutData> */
final class CheckoutType extends AbstractType
{
    /** @param list<string> $shippingCountries */
    public function __construct(#[Autowire('%app.shipping_countries%')] private readonly array $shippingCountries)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('shipping', PostalAddressType::class, ['allowed_countries' => $this->shippingCountries])
            ->add('billingSameAsShipping', CheckboxType::class, ['label' => 'Adresse de facturation identique à la livraison', 'required' => false])
            ->add('billing', PostalAddressType::class)
            ->add('cartFingerprint', HiddenType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CheckoutData::class]);
    }
}
