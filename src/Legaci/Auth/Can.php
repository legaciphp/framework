<?php

namespace Legaci\Auth;

use Attribute;

/**
 * Requires an ability on a route, after its other middleware, so put the
 * route behind "auth" too. The ability's check receives the route's
 * parameters by name:
 *
 *     #[Delete('/users/{id}', middleware: 'auth')]
 *     #[Can('users.delete')]
 *     public function destroy(int $id): void
 *
 * Repeat it to require several abilities. In a module's or domain's
 * middleware list, "can:users.delete" does the same.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Can
{
    public function __construct(public string $ability)
    {
    }
}
