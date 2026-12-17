<?php

namespace Legaci\Routing\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Post extends Route
{
    public function __construct(string $uri, ?string $name = null, string|array $middleware = [], array $where = [], ?int $status = null)
    {
        parent::__construct(['POST'], $uri, $name, $middleware, $where, $status);
    }
}
