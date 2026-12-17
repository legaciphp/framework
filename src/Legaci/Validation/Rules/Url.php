<?php

namespace Legaci\Validation\Rules;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Url implements Rule
{
    public function validate(mixed $value): ?string
    {
        return filter_var($value, FILTER_VALIDATE_URL) === false ? 'Must be a valid URL.' : null;
    }
}
