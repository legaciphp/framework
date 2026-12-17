<?php

namespace Legaci\Validation\Rules;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Url implements Rule
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value): ?string
    {
        return filter_var($value, FILTER_VALIDATE_URL) === false ? ($this->message ?? 'Must be a valid URL.') : null;
    }
}
