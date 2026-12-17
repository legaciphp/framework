<?php

namespace Legaci\Validation\Rules;

/**
 * A validation rule used as an attribute on an Input constructor parameter.
 * Rules run only after the value has the parameter's type.
 */
interface Rule
{
    /**
     * Return an error message, or null when the value passes.
     */
    public function validate(mixed $value): ?string;
}
