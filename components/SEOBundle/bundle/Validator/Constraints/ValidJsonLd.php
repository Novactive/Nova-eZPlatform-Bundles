<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Validator\Constraints;

use Attribute;
use Symfony\Component\Validator\Constraint;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD)]
class ValidJsonLd extends Constraint
{
    public string $message = 'novaseo.jsonld.invalid_json';
}
