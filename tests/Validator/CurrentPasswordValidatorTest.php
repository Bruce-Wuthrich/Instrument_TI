<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Entity\User;
use App\Service\Account\PasswordAttemptGuard;
use App\Validator\CurrentPassword;
use App\Validator\CurrentPasswordValidator;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/** @extends ConstraintValidatorTestCase<CurrentPasswordValidator> */
final class CurrentPasswordValidatorTest extends ConstraintValidatorTestCase
{
    private Stub&Security $security;
    private Stub&UserPasswordHasherInterface $hasher;
    private PasswordAttemptGuard $guard;
    private User $user;

    protected function createValidator(): CurrentPasswordValidator
    {
        $this->user = new User('a@test.fr', 'Camille', 'Dupont', 'hash');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->user, new UuidV7());
        $this->security = $this->createStub(Security::class);
        $this->security->method('getUser')->willReturn($this->user);
        $this->hasher = $this->createStub(UserPasswordHasherInterface::class);
        $this->hasher->method('isPasswordValid')->willReturnCallback(static fn (User $u, string $clair): bool => 'actuel-123456' === $clair);
        $this->guard = new PasswordAttemptGuard(new RateLimiterFactory(
            ['id' => 'test', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '24 hours'],
            new InMemoryStorage(),
        ));

        return new CurrentPasswordValidator($this->security, $this->hasher, $this->guard);
    }

    public function testLeBonMotDePasseEstAccepteSansConsommerDEssai(): void
    {
        $this->validator->validate('actuel-123456', new CurrentPassword());

        $this->assertNoViolation();
        self::assertSame(5, $this->guard->status($this->user)->getRemainingTokens(), 'Une validation réussie n\'est pas un échec.');
    }

    public function testUnMauvaisMotDePasseLeveUneViolationEtEnregistreUnEchec(): void
    {
        $this->validator->validate('pas-le-bon', new CurrentPassword());

        $this->buildViolation('validation.current_password_invalid')->assertRaised();
        self::assertSame(4, $this->guard->status($this->user)->getRemainingTokens());
    }

    public function testChaqueMauvaisEssaiEstCompte(): void
    {
        $this->validator->validate('faux-1', new CurrentPassword());
        $this->validator->validate('faux-2', new CurrentPassword());

        self::assertSame(3, $this->guard->status($this->user)->getRemainingTokens());
    }

    public function testNullEtVideNeFontRienEtNeConsommentRien(): void
    {
        $this->validator->validate(null, new CurrentPassword());
        $this->validator->validate('', new CurrentPassword());

        $this->assertNoViolation();
        self::assertSame(5, $this->guard->status($this->user)->getRemainingTokens());
    }

    public function testSansUtilisateurConnecteLaValeurEstRefuseeSansCompteur(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $validateur = new CurrentPasswordValidator($security, $this->hasher, $this->guard);
        $validateur->initialize($this->context);

        $validateur->validate('actuel-123456', new CurrentPassword());

        $this->buildViolation('validation.current_password_invalid')->assertRaised();
        self::assertSame(5, $this->guard->status($this->user)->getRemainingTokens(), 'Pas d\'utilisateur : rien à compter.');
    }

    public function testUneValeurNonTexteEstRefuseeEtCompteeCommeUnEchec(): void
    {
        $this->validator->validate(['tableau'], new CurrentPassword());

        $this->buildViolation('validation.current_password_invalid')->assertRaised();
        self::assertSame(4, $this->guard->status($this->user)->getRemainingTokens());
    }

    public function testUneContrainteDUnAutreTypeLeveUneException(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('x', new NotBlank());
    }
}
