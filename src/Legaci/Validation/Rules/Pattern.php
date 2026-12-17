<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Requires a string to match a regular expression: #[Pattern('/^[A-Z]{2}\d+$/')].
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Pattern implements Rule
{
    public function __construct(public string $pattern, public string $message = 'Has an invalid format.')
    {
    }

    public function validate(mixed $value): ?string
    {
        return preg_match($this->pattern, (string) $value) === 1 ? null : $this->message;
    }
}
