<?php

namespace Legaci\Auth;

use Legaci\Http\Exceptions\HttpException;

/**
 * A request to a route behind the auth middleware wasn't authenticated.
 * Rendered as 401 with a WWW-Authenticate challenge. $reason says why, so a
 * custom exception handler can word each case:
 *
 *  - "missing": no Authorization: Bearer header
 *  - "invalid": the token is malformed, forged, expired, or unknown
 *  - "claims": the token is genuine, but its claims aren't acceptable
 *
 * @phpstan-consistent-constructor
 */
class AuthenticationException extends HttpException
{
    public function __construct(public readonly string $reason, string $message = 'Unauthenticated.')
    {
        parent::__construct(401, $message, ['WWW-Authenticate' => 'Bearer']);
    }

    public static function missing(): static
    {
        return new static('missing');
    }

    public static function invalid(): static
    {
        return new static('invalid');
    }

    public static function claims(string $message = 'Unauthenticated.'): static
    {
        return new static('claims', $message);
    }
}
