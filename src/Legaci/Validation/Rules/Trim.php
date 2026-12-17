<?php

namespace Legaci\Validation\Rules;

use Attribute;

/**
 * Trims whitespace from a string before its type and rules are checked. A
 * value that is blank once trimmed counts as missing, so a required field
 * rejects "   " with its required message.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Trim
{
}
