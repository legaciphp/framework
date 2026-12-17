<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Types the items of an array parameter: #[ListOf(LineItemInput::class)]
 * builds and validates each item. Items may be Input classes, backed enums,
 * or "int", "float", "string", or "bool".
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class ListOf
{
    public function __construct(public string $type)
    {
    }
}
