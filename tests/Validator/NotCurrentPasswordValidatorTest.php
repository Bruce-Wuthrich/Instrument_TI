<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Entity\User;
use App\Validator\NotCurrentPassword;
use App\Validator\NotCurrentPasswordValidator;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/** @extends ConstraintValidatorTestCase<NotCurrentPasswordValidator> */
final class NotCurrentPasswordValidatorTest extends ConstraintValidatorTestCase
{
    private Stub&Security $security;
    private Stub&UserPasswordHasherInterface $hasher;
    private User $user;

    protected function createValidator(): NotCurrentPasswordValidator
    {
        $this->user = new User('a@test.fr', 'Camille', 'Dupont', 'hash');
        $this->security = $this->createStub(Security::class);
        $this->security->method('getUser')->willReturn($this->user);
        $this->hasher = $this->createStub(UserPasswordHasherInterface::class);
        $this->hasher->method('isPasswordValid')->willReturnCallback(static fn (User $u, string $clair): bool => 'actuel-123456' === $clair);

        return new NotCurrentPasswordValidator($this->security, $this->hasher);
    }

    public function testUnMotDePasseIdentiqueALActuelEstRefuse(): void
    {
        $this->validator->validate('actuel-123456', new NotCurrentPassword());

        $this->buildViolation('validation.password_same_as_current')->assertRaised();
    }

    public function testUnMotDePasseDifferentEstAccepte(): void
    {
        $this->validator->validate('autre-mot-de-passe', new NotCurrentPassword());

        $this->assertNoViolation();
    }

    public function testNullEtVideSontIgnores(): void
    {
        $this->validator->validate(null, new NotCurrentPassword());
        $this->validator->validate('', new NotCurrentPassword());

        $this->assertNoViolation();
    }

    public function testSansUtilisateurConnecteAucuneViolation(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $validateur = new NotCurrentPasswordValidator($security, $this->hasher);
        $validateur->initialize($this->context);

        $validateur->validate('actuel-123456', new NotCurrentPassword());

        $this->assertNoViolation();
    }

    public function testUneContrainteDUnAutreTypeLeveUneException(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('x', new \Symfony\Component\Validator\Constraints\NotBlank());
    }
}
