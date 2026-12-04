<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Embeddable\PostalAddress;
use Zenstruck\Foundry\ObjectFactory;

/**
 * Fabrique d'adresses postales (objet valeur non persisté seul, copié dans la commande).
 *
 * @extends ObjectFactory<PostalAddress>
 */
final class PostalAddressFactory extends ObjectFactory
{
    public static function class(): string
    {
        return PostalAddress::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'firstName' => self::faker()->firstName(),
            'lastName' => self::faker()->lastName(),
            'street' => self::faker()->streetAddress(),
            'postalCode' => self::faker()->postcode(),
            'city' => self::faker()->city(),
            'countryCode' => 'FR',
            'company' => null,
            'streetComplement' => null,
            'phone' => null,
        ];
    }
}
