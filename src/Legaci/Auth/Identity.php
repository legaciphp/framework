<?php

namespace Legaci\Auth;

/**
 * Who a verified token belongs to: the user's ID, the scopes the token
 * grants, and, for JWTs, the token's claims, such as ['sub' => '42',
 * 'username' => 'ada', 'exp' => 1797600000]. A token issued without scopes
 * grants every one, which ['*'] stands for.
 */
final class Identity
{
    /**
     * @param  array<string, mixed>  $claims
     * @param  list<string>  $scopes
     */
    public function __construct(
        public readonly int|string $id,
        public readonly array $claims = [],
        public readonly array $scopes = ['*'],
    ) {
    }

    /**
     * Whether the token grants $scope, such as "notes:write".
     */
    public function can(string $scope): bool
    {
        return in_array('*', $this->scopes, true) || in_array($scope, $this->scopes, true);
    }

    /**
     * Scopes from a space-separated string, as OAuth writes them, or a list.
     * Null, as from a token issued before scopes existed, grants every one.
     *
     * @param  string|list<mixed>|null  $scopes
     * @return list<string>
     */
    public static function parseScopes(string|array|null $scopes): array
    {
        if ($scopes === null) {
            return ['*'];
        }

        $list = is_string($scopes) ? (preg_split('/\s+/', trim($scopes), -1, PREG_SPLIT_NO_EMPTY) ?: []) : $scopes;

        return array_values(array_unique(array_filter($list, fn (mixed $scope) => is_string($scope) && $scope !== '')));
    }
}
