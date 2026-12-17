<?php

namespace Legaci\Validation\Rules;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Max implements Rule
{
    public function __construct(public int|float $max)
    {
    }

    public function validate(mixed $value): ?string
    {
        return $value > $this->max ? "Must be at most {$this->max}." : null;
    }
}
