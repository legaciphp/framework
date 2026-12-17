<?php

namespace Legaci\Validation\Rules;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Email implements Rule
{
    public function validate(mixed $value): ?string
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'Must be a valid email address.' : null;
    }
}
