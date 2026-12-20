<?php

namespace Legaci\Auth;

use Attribute;

/**
 * Requires the request's token to grant a scope, such as one a user gave
 * a script or another app: database tokens list theirs when issued, and a
 * JWT's "scope" claim lists its own. Put the route behind "auth" too:
 *
 *     #[Post('/notes', middleware: 'auth')]
 *     #[Scope('notes:write')]
 *     public function store(NoteInput $input): Note
 *
 * Repeat it, or list several, to require them all. A token missing one is
 * answered 403. A token issued without scopes grants every scope. In a
 * module's or domain's middleware list, "scope:notes:write" does the same.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Scope
{
    /** @var list<string> */
    public readonly array $scopes;

    public function __construct(string ...$scopes)
    {
        $this->scopes = array_values($scopes);
    }
}
