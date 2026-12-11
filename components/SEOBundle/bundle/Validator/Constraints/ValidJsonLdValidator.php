<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Validator\Constraints;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\JsonLdValidator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class ValidJsonLdValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidJsonLd) {
            throw new UnexpectedTypeException($constraint, ValidJsonLd::class);
        }

        $error = JsonLdValidator::getError(\is_string($value) ? $value : null);
        if (null !== $error) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ error }}', $error)
                ->setTranslationDomain('novaseo_validators')
                ->addViolation();
        }
    }
}
