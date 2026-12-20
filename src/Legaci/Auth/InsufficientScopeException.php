<?php

namespace Legaci\Auth;

/**
 * The token doesn't grant a scope the route requires. Rendered as 403 with
 * the challenge RFC 6750 defines, so a client can ask for a token that does:
 * WWW-Authenticate: Bearer error="insufficient_scope", scope="notes:write".
 */
class InsufficientScopeException extends AuthorizationException
{
    /**
     * @param  list<string>  $scopes  The scopes the token lacks
     */
    public function __construct(public readonly array $scopes)
    {
        parent::__construct('scope:'.implode(',', $scopes), 'The token lacks the '.implode(' and ', $scopes).' '.(count($scopes) === 1 ? 'scope' : 'scopes').'.');
        $this->headers = ['WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="'.implode(' ', $scopes).'"'];
    }
}
