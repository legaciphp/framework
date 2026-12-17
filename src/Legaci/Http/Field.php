<?php

namespace Legaci\Http;

use Attribute;

/**
 * Sets the JSON name of one input or output field, overriding the app's
 * field_case setting: #[Field('zip')] public string $postcode.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Field
{
    public function __construct(public string $name)
    {
    }
}
