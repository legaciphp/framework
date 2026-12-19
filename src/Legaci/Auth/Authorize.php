<?php

namespace Legaci\Auth;

use Closure;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "can" and added by #[Can]: asks the Gate for
 * an ability, passing the route's parameters, before the action runs.
 */
class Authorize
{
    public function __construct(protected Gate $gate)
    {
    }

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $this->gate->authorize($ability, $request->attributes->get('_route_params', []));

        return $next($request);
    }
}
