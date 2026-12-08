<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Category;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class CategoryDepthValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CategoryDepth) {
            throw new UnexpectedTypeException($constraint, CategoryDepth::class);
        }

        if (!$value instanceof Category) {
            throw new UnexpectedTypeException($value, Category::class);
        }

        $parent = $value->getParent();

        if (null !== $parent) {
            if ($parent === $value) {
                $this->context->buildViolation($constraint->selfParentMessage)
                    ->atPath('parent')
                    ->addViolation();

                return;
            }

            if (null !== $parent->getParent()) {
                $this->context->buildViolation($constraint->depthMessage)
                    ->atPath('parent')
                    ->addViolation();
            }

            if (!$value->getChildren()->isEmpty()) {
                $this->context->buildViolation($constraint->hasChildrenMessage)
                    ->atPath('parent')
                    ->addViolation();
            }

            if (!$parent->getProducts()->isEmpty()) {
                $this->context->buildViolation($constraint->parentHasProductsMessage)
                    ->atPath('parent')
                    ->addViolation();
            }
        }

        if (!$value->getChildren()->isEmpty() && !$value->getProducts()->isEmpty()) {
            $this->context->buildViolation($constraint->productsAndChildrenMessage)
                ->atPath('products')
                ->addViolation();
        }
    }
}
