<?php

namespace Legaci\Auth;

use Closure;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "auth": requires a valid "Authorization: Bearer"
 * token, checked by the TokenVerifier config('auth.tokens') picks, and logs
 * its user in for the request. Otherwise it throws AuthenticationException,
 * which answers 401.
 */
class Authenticate
{
    public function __construct(protected TokenVerifier $tokens, protected Auth $auth)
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

        return $next($request);
    }
}
