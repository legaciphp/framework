<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Limits the characters in a string or the items in an array.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Length implements Rule
{
    public function __construct(public ?int $min = null, public ?int $max = null, public ?string $message = null)
    {
    }

    public function validate(mixed $value): ?string
    {
        $length = is_array($value) ? count($value) : mb_strlen((string) $value);
        $unit = is_array($value) ? 'items' : 'characters';

        return match (true) {
            $this->min !== null && $length < $this->min => $this->message ?? "Must be at least {$this->min} {$unit}.",
            $this->max !== null && $length > $this->max => $this->message ?? "Must be at most {$this->max} {$unit}.",
            default => null,
        };
    }
}
