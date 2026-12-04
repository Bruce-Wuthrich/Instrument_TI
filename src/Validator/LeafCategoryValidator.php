<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Category;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class LeafCategoryValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof LeafCategory) {
            throw new UnexpectedTypeException($constraint, LeafCategory::class);
        }

        if (null === $value) {
            return;
        }

        if (!$value instanceof Category) {
            throw new UnexpectedTypeException($value, Category::class);
        }

        if (!$value->getChildren()->isEmpty()) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ category }}', $value->getName())
                ->addViolation();
        }
    }
}
