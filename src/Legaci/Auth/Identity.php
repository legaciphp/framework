<?php

namespace Legaci\Auth;

/**
 * Who a verified token belongs to: the user's ID and, for JWTs, the token's
 * claims, such as ['sub' => '42', 'username' => 'ada', 'exp' => 1797600000].
 */
final class Identity
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(public readonly int|string $id, public readonly array $claims = [])
    {
    }
}
