<?php

namespace Legaci\Validation\Rules;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Min implements Rule
{
    public function __construct(public int|float $min, public ?string $message = null)
    {
    }

    public function validate(mixed $value): ?string
    {
        return $value < $this->min ? ($this->message ?? "Must be at least {$this->min}.") : null;
    }
}
