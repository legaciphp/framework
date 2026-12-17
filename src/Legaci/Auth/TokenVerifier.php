<?php

namespace Legaci\Auth;

/**
 * Turns a bearer token into the identity it belongs to. config('auth.tokens')
 * picks the one the auth middleware uses: "database" (Tokens) or "jwt" (Jwt).
 * Bind your own implementation to accept other kinds of token.
 */
interface TokenVerifier
{
    /**
     * @return Identity|null null when the token isn't valid
     *
     * @throws AuthenticationException when the token is valid but its claims aren't acceptable
     */
    public function verify(string $token): ?Identity;
}
