<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\User;
use App\Service\Account\PasswordAttemptGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class CurrentPasswordValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Security $security,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly PasswordAttemptGuard $guard,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CurrentPassword) {
            throw new UnexpectedTypeException($constraint, CurrentPassword::class);
        }
        if (null === $value || '' === $value) {
            return; // vide : signalé par NotBlank
        }

        $user = $this->security->getUser();
        if ($user instanceof User && \is_string($value) && $this->hasher->isPasswordValid($user, $value)) {
            return;
        }

        if ($user instanceof User) {
            $this->guard->registerFailure($user);
        }
        $this->context->buildViolation($constraint->message)->addViolation();
    }
}
