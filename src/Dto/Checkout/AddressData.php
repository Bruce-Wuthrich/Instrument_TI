<?php

declare(strict_types=1);

namespace App\Dto\Checkout;

use Symfony\Component\Validator\Constraints as Assert;

/** Adresse saisie au passage en caisse (convertie en `PostalAddress` à la création de la commande). */
final class AddressData
{
    #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
    #[Assert\Length(max: 100, maxMessage: 'Le prénom ne peut pas dépasser {{ limit }} caractères.')]
    public string $firstName = '';

    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public string $lastName = '';

    #[Assert\Length(max: 150, maxMessage: 'La société ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $company = null;

    #[Assert\NotBlank(message: 'La rue est obligatoire.')]
    #[Assert\Length(max: 255, maxMessage: 'La rue ne peut pas dépasser {{ limit }} caractères.')]
    public string $street = '';

    #[Assert\Length(max: 255, maxMessage: 'Le complément d\'adresse ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $streetComplement = null;

    #[Assert\NotBlank(message: 'Le code postal est obligatoire.')]
    #[Assert\Length(max: 20, maxMessage: 'Le code postal ne peut pas dépasser {{ limit }} caractères.')]
    public string $postalCode = '';

    #[Assert\NotBlank(message: 'La ville est obligatoire.')]
    #[Assert\Length(max: 100, maxMessage: 'La ville ne peut pas dépasser {{ limit }} caractères.')]
    public string $city = '';

    #[Assert\NotBlank(message: 'Le pays est obligatoire.')]
    #[Assert\Country(message: 'Le code pays « {{ value }} » n\'est pas valide.')]
    public ?string $countryCode = 'FR';

    #[Assert\Length(max: 30, maxMessage: 'Le téléphone ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $phone = null;
}
