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
        #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
        #[Assert\Length(max: 100, maxMessage: 'Le prénom ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $firstName,

        #[ORM\Column(type: Types::STRING, length: 100)]
        #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
        #[Assert\Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $lastName,

        #[ORM\Column(type: Types::STRING, length: 255)]
        #[Assert\NotBlank(message: 'La rue est obligatoire.')]
        #[Assert\Length(max: 255, maxMessage: 'La rue ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $street,

        #[ORM\Column(type: Types::STRING, length: 20)]
        #[Assert\NotBlank(message: 'Le code postal est obligatoire.')]
        #[Assert\Length(max: 20, maxMessage: 'Le code postal ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $postalCode,

        #[ORM\Column(type: Types::STRING, length: 100)]
        #[Assert\NotBlank(message: 'La ville est obligatoire.')]
        #[Assert\Length(max: 100, maxMessage: 'La ville ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $city,

        #[ORM\Column(type: Types::STRING, length: 2, options: ['fixed' => true])]
        #[Assert\NotBlank(message: 'Le pays est obligatoire.')]
        #[Assert\Country(message: 'Le code pays « {{ value }} » n\'est pas valide.')]
        public readonly string $countryCode,

        #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
        #[Assert\Length(max: 150, maxMessage: 'La société ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $company = null,

        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        #[Assert\Length(max: 255, maxMessage: 'Le complément d\'adresse ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $streetComplement = null,

        #[ORM\Column(type: Types::STRING, length: 30, nullable: true)]
        #[Assert\Length(max: 30, maxMessage: 'Le téléphone ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $phone = null,
    ) {
    }
}
