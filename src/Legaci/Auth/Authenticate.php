<?php

namespace Legaci\Auth;

use Closure;
use Legaci\Http\Request;
use Legaci\Tenancy\Tenancy;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "auth": requires a valid "Authorization: Bearer"
 * token, checked by the TokenVerifier config('auth.tokens') picks, and logs
 * its user in for the request. Otherwise it throws AuthenticationException,
 * which answers 401.
 */
class Authenticate
{
    public function __construct(protected TokenVerifier $tokens, protected Auth $auth, protected Tenancy $tenancy)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->headers->get('Authorization');

        if (! str_starts_with($header, 'Bearer ')) {
            throw AuthenticationException::missing();
        }

        $token = trim(substr($header, 7));
        $identity = $token === '' ? null : $this->tokens->verify($token);

        $this->auth->login($identity ?? throw AuthenticationException::invalid());

        // When "tenant" ran first, the user must belong to its tenant.
        $this->tenancy->authorize($this->auth);

        return $next($request);
    }
}
