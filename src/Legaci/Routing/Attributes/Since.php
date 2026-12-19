<?php

namespace Legaci\Routing\Attributes;

use Attribute;

/**
 * The first API version a route is in, on an action or its controller:
 * #[Since('v2')]. Without it, a route is in every version up to #[Until].
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Since
{
    public function __construct(public string $version)
    {
    }
}
