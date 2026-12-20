<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Types the items of an array parameter: #[ListOf(LineItemInput::class)]
 * builds and validates each item. Items may be Input classes, backed enums,
 * or "int", "float", "string", or "bool".
 *
 * On an action that returns an array or a Page, it types the items for
 * OpenAPI and the TypeScript client: #[ListOf(ContactRow::class)].
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final class ListOf
{
    /**
     * @param  class-string|"int"|"float"|"string"|"bool"  $type
     */
    public function __construct(public string $type)
    {
    }
}
