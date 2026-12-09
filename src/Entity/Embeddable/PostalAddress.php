<?php

declare(strict_types=1);

namespace App\Entity\Embeddable;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Adresse postale copiée dans la commande (objet valeur immuable, ADR 0004).
 */
#[ORM\Embeddable]
final class PostalAddress
{
    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 100)]
        #[Assert\NotBlank(message: 'validation.first_name_required')]
        #[Assert\Length(max: 100, maxMessage: 'validation.first_name_too_long')]
        public readonly string $firstName,

        #[ORM\Column(type: Types::STRING, length: 100)]
        #[Assert\NotBlank(message: 'validation.last_name_required')]
        #[Assert\Length(max: 100, maxMessage: 'validation.last_name_too_long')]
        public readonly string $lastName,

        #[ORM\Column(type: Types::STRING, length: 255)]
        #[Assert\NotBlank(message: 'validation.street_required')]
        #[Assert\Length(max: 255, maxMessage: 'validation.street_too_long')]
        public readonly string $street,

        #[ORM\Column(type: Types::STRING, length: 20)]
        #[Assert\NotBlank(message: 'validation.postal_code_required')]
        #[Assert\Length(max: 20, maxMessage: 'validation.postal_code_too_long')]
        public readonly string $postalCode,

        #[ORM\Column(type: Types::STRING, length: 100)]
        #[Assert\NotBlank(message: 'validation.city_required')]
        #[Assert\Length(max: 100, maxMessage: 'validation.city_too_long')]
        public readonly string $city,

        #[ORM\Column(type: Types::STRING, length: 2, options: ['fixed' => true])]
        #[Assert\NotBlank(message: 'validation.country_required')]
        #[Assert\Country(message: 'validation.country_invalid')]
        public readonly string $countryCode,

        #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
        #[Assert\Length(max: 150, maxMessage: 'validation.company_too_long')]
        public readonly ?string $company = null,

        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        #[Assert\Length(max: 255, maxMessage: 'validation.street_complement_too_long')]
        public readonly ?string $streetComplement = null,

        #[ORM\Column(type: Types::STRING, length: 30, nullable: true)]
        #[Assert\Length(max: 30, maxMessage: 'validation.phone_too_long')]
        public readonly ?string $phone = null,
    ) {
    }
}
