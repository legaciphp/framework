<?php

namespace Legaci\Routing\Attributes;

use Attribute;

/**
 * The last API version a route is in, on an action or its controller:
 * #[Until('v1')] for an action that v2 replaced.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Until
{
    public function __construct(public string $version)
    {
    }
}
