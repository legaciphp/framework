<?php

namespace Legaci\Auth;

use Legaci\Http\Exceptions\HttpException;

/**
 * The signed-in user lacks an ability. Rendered as 403; $ability says which,
 * so a custom exception handler can word each case.
 */
class AuthorizationException extends HttpException
{
    public function __construct(public readonly string $ability, string $message = 'This action is not allowed.')
    {
        parent::__construct(403, $message);
    }
}
