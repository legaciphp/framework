<?php

namespace Legaci\Auth;

use Closure;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "auth": requires a valid "Authorization: Bearer"
 * token and logs its user in for the request, or answers 401.
 */
class Authenticate
{
    public function __construct(protected Tokens $tokens, protected Auth $auth)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->headers->get('Authorization');
        $token = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
        $userId = $token === '' ? null : $this->tokens->userId($token);

        if ($userId === null) {
            throw new HttpException(401, 'Unauthenticated.', ['WWW-Authenticate' => 'Bearer']);
        }

        $this->auth->login($userId);

        return $next($request);
    }
}
