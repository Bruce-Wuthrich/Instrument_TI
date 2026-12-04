<?php

declare(strict_types=1);

namespace App\Tests\Dto;

use App\Dto\Checkout\AddressData;
use App\Dto\Checkout\CheckoutData;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * La conversion AddressData vers PostalAddress est portée par `OrderPlacer` (méthode privée) :
 * elle est vérifiée de bout en bout dans OrderPlacerTest. Ici, validation des DTO.
 */
final class AddressDataTest extends KernelTestCase
{
    private function validateur(): ValidatorInterface
    {
        return self::getContainer()->get(ValidatorInterface::class);
    }

    private function adresseValide(): AddressData
    {
        $a = new AddressData();
        $a->firstName = 'Ada';
        $a->lastName = 'Lovelace';
        $a->street = '1 rue du Violon';
        $a->postalCode = '75001';
        $a->city = 'Paris';
        $a->countryCode = 'FR';

        return $a;
    }

    public function testAdresseValideSansViolation(): void
    {
        self::assertCount(0, $this->validateur()->validate($this->adresseValide()));
    }

    public function testChampsObligatoires(): void
    {
        $violations = $this->validateur()->validate(new AddressData());
        $chemins = array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($violations));

        foreach (['firstName', 'lastName', 'street', 'postalCode', 'city'] as $champ) {
            self::assertContains($champ, $chemins, sprintf('« %s » doit être obligatoire.', $champ));
        }
    }

    public function testCodePaysInvalideRefuse(): void
    {
        $a = $this->adresseValide();
        $a->countryCode = 'ZZ';

        self::assertGreaterThan(0, count($this->validateur()->validate($a)), 'Un code pays inexistant doit être refusé.');
    }

    public function testFacturationIgnoreeSiIdentiqueALaLivraison(): void
    {
        $d = new CheckoutData();
        $d->shipping = $this->adresseValide();
        $d->billingSameAsShipping = true;
        $d->cartFingerprint = 'abc';

        self::assertCount(0, $this->validateur()->validate($d), 'La facturation vide ne doit pas être validée si identique.');
        self::assertSame($d->shipping, $d->effectiveBilling());
    }

    public function testFacturationValideeSiDifferente(): void
    {
        $d = new CheckoutData();
        $d->shipping = $this->adresseValide();
        $d->billingSameAsShipping = false;
        $d->cartFingerprint = 'abc';

        $violations = $this->validateur()->validate($d);

        self::assertGreaterThan(0, count($violations), 'Une facturation différente et vide doit être refusée.');
        self::assertSame($d->billing, $d->effectiveBilling());
    }

    public function testEmpreinteObligatoire(): void
    {
        $d = new CheckoutData();
        $d->shipping = $this->adresseValide();

        self::assertGreaterThan(0, count($this->validateur()->validate($d)));
    }
}
