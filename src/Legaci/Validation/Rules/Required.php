<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Makes a field required, even when it is nullable or has a default, and
 * sets the error it gets when missing or blank:
 * #[Required(message: 'Tell us your name.')].
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Required
{
    public function __construct(public string $message = 'This field is required.')
    {
    }
}
