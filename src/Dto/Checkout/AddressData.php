<?php

declare(strict_types=1);

namespace App\Dto\Checkout;

use Symfony\Component\Validator\Constraints as Assert;

/** Adresse saisie au passage en caisse (convertie en `PostalAddress` à la création de la commande). */
final class AddressData
{
    #[Assert\NotBlank(message: 'validation.first_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.first_name_too_long')]
    public string $firstName = '';

    #[Assert\NotBlank(message: 'validation.last_name_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.last_name_too_long')]
    public string $lastName = '';

    #[Assert\Length(max: 150, maxMessage: 'validation.company_too_long')]
    public ?string $company = null;

    #[Assert\NotBlank(message: 'validation.street_required')]
    #[Assert\Length(max: 255, maxMessage: 'validation.street_too_long')]
    public string $street = '';

    #[Assert\Length(max: 255, maxMessage: 'validation.street_complement_too_long')]
    public ?string $streetComplement = null;

    #[Assert\NotBlank(message: 'validation.postal_code_required')]
    #[Assert\Length(max: 20, maxMessage: 'validation.postal_code_too_long')]
    public string $postalCode = '';

    #[Assert\NotBlank(message: 'validation.city_required')]
    #[Assert\Length(max: 100, maxMessage: 'validation.city_too_long')]
    public string $city = '';

    #[Assert\NotBlank(message: 'validation.country_required')]
    #[Assert\Country(message: 'validation.country_invalid')]
    public ?string $countryCode = 'FR';

    #[Assert\Length(max: 30, maxMessage: 'validation.phone_too_long')]
    public ?string $phone = null;
}
