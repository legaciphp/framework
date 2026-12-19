<?php

namespace Legaci\Routing\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Delete extends Route
{
    public function __construct(string $uri, ?string $name = null, string|array $middleware = [], array $where = [], ?int $status = null, array $errors = [])
    {
        parent::__construct(['DELETE'], $uri, $name, $middleware, $where, $status, $errors);
    }
}
