<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Sets the error a field gets when its value has the wrong type, such as a
 * number sent for a string: #[WrongType(message: 'Send the body as text.')].
 * Errors inside a nested input or a list keep their own messages.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class WrongType
{
    public function __construct(public string $message)
    {
    }
}
