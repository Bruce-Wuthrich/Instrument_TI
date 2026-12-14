<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\EmailNormalizer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class EmailAvailableValidator extends ConstraintValidator
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Security $security,
        private readonly EmailNormalizer $emails,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EmailAvailable) {
            throw new UnexpectedTypeException($constraint, EmailAvailable::class);
        }
        if (!\is_string($value) || '' === trim($value)) {
            return;
        }

        // Même normalisation qu'à l'inscription.
        $other = $this->users->findOneBy(['email' => $this->emails->normalize($value)]);
        if (null === $other) {
            return;
        }

        $current = $this->security->getUser();
        if ($current instanceof User && $other->getId()->equals($current->getId())) {
            return;
        }

        $this->context->buildViolation($constraint->message)->addViolation();
    }
}
