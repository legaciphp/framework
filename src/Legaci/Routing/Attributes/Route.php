<?php

namespace Legaci\Routing\Attributes;

use Attribute;

/**
 * Declares a route on a controller method:
 * #[Route(['GET', 'HEAD'], '/users/{id}', name: 'users.show')].
 * Get, Post, Put, Patch, and Delete are shorthands for one method.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Route
{
    /**
     * @param  list<string>  $methods
     * @param  string|list<string>  $middleware
     * @param  array<string, string>  $where  Parameter patterns, such as ['id' => '[0-9]+']
     * @param  int|null  $status  Status code for returned data, such as 201
     * @param  list<int>  $errors  Error statuses the action itself answers, such as [404] from abort(404)
     */
    public function __construct(
        public array $methods,
        public string $uri,
        public ?string $name = null,
        public string|array $middleware = [],
        public array $where = [],
        public ?int $status = null,
        public array $errors = [],
    ) {
    }
}
