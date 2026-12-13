<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Validator\EmailAvailable;
use App\Validator\EmailAvailableValidator;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * `EmailAvailable` : l'email d'un AUTRE compte est refusé (normalisé en minuscules, sans espaces),
 * celui de l'utilisateur connecté est accepté. Le dépôt et la sécurité sont simulés (aucune base).
 *
 * @extends ConstraintValidatorTestCase<EmailAvailableValidator>
 */
final class EmailAvailableValidatorTest extends ConstraintValidatorTestCase
{
    private Stub&UserRepository $users;
    private Stub&Security $security;
    private User $moi;
    private User $autre;

    protected function createValidator(): EmailAvailableValidator
    {
        $this->moi = new User('moi@test.fr', 'Camille', 'Dupont', 'hash');
        $this->autre = new User('autre@test.fr', 'Louis', 'Martin', 'hash');
        $this->users = $this->createStub(UserRepository::class);
        $this->users->method('findOneBy')->willReturnCallback(fn (array $criteres): ?User => match ($criteres['email']) {
            'moi@test.fr' => $this->moi,
            'autre@test.fr' => $this->autre,
            default => null,
        });
        $this->security = $this->createStub(Security::class);
        $this->security->method('getUser')->willReturn($this->moi);

        return new EmailAvailableValidator($this->users, $this->security, new \App\Security\EmailNormalizer());
    }

    public function testUnEmailLibreEstAccepte(): void
    {
        $this->validator->validate('libre@test.fr', new EmailAvailable());

        $this->assertNoViolation();
    }

    public function testLEmailActuelDeLUtilisateurConnecteEstAccepteQuelleQueSoitLaCasse(): void
    {
        $this->validator->validate('  Moi@Test.fr ', new EmailAvailable());

        $this->assertNoViolation();
    }

    public function testLEmailDUnAutreCompteEstRefuseQuelleQueSoitLaCasse(): void
    {
        $this->validator->validate('  AUTRE@Test.fr', new EmailAvailable());

        $this->buildViolation('validation.email_taken')->assertRaised();
    }

    public function testSansUtilisateurConnecteUnEmailExistantEstRefuse(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $validateur = new EmailAvailableValidator($this->users, $security, new \App\Security\EmailNormalizer());
        $validateur->initialize($this->context);

        $validateur->validate('moi@test.fr', new EmailAvailable());

        $this->buildViolation('validation.email_taken')->assertRaised();
    }

    public function testNullVideEtNonChaineSontIgnores(): void
    {
        $this->validator->validate(null, new EmailAvailable());
        $this->validator->validate('   ', new EmailAvailable());
        $this->validator->validate(42, new EmailAvailable());

        $this->assertNoViolation();
    }

    public function testUneContrainteDUnAutreTypeLeveUneException(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('x@test.fr', new NotBlank());
    }
}
