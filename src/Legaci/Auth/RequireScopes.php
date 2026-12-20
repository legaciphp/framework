<?php

namespace Legaci\Auth;

use Closure;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "scope" and added by #[Scope]: requires the
 * signed-in token to grant every scope given, as in "scope:notes:read,notes:write".
 */
class RequireScopes
{
    public function __construct(protected Auth $auth)
    {
    }

    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        if (! $this->auth->check()) {
            throw AuthenticationException::missing();
        }

        $missing = array_values(array_filter($scopes, fn (string $scope) => ! $this->auth->hasScope($scope)));

        if ($missing !== []) {
            throw new InsufficientScopeException($missing);
        }

        return $next($request);
    }
}
