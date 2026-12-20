<?php

namespace Legaci\Auth;

use Legaci\Database\Connection;

/**
 * Issues and checks database API tokens, the default kind for the auth
 * middleware (config('auth.tokens') = "database"). A token is shown once when issued; the
 * database keeps only its SHA-256 hash, so a leaked table can't be replayed.
 * Tokens live in an "api_tokens" table with columns id, user_id, name, hash
 * (unique), created_at, last_used_at, and scopes; the starter app's
 * migrations create it. A token issued without scopes grants every scope,
 * and needs no scopes column, so an app from before 0.12 keeps working.
 */
class Tokens implements TokenVerifier
{
    public function __construct(protected Connection $db)
    {
    }

    /**
     * Create a token for a user and return it in plain text, prefixed so
     * secret scanners can spot it: "lgc_" and 40 hex characters.
     *
     * @param  list<string>  $scopes  What the token may do, such as ['notes:read']; ['*'] for everything
     */
    public function issue(int|string $userId, string $name = 'default', array $scopes = ['*']): string
    {
        $token = 'lgc_'.bin2hex(random_bytes(20));
        $scopes = Identity::parseScopes($scopes);

        $this->db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => $name,
            'hash' => hash('sha256', $token),
            'created_at' => gmdate('Y-m-d H:i:s'),
            // Stored space-separated, as OAuth writes scopes; none means every scope.
            ...(in_array('*', $scopes, true) ? [] : ['scopes' => implode(' ', $scopes)]),
        ]);

        return $token;
    }

    /**
     * The ID of the user a token belongs to, or null for an unknown token.
     */
    public function userId(string $token): int|string|null
    {
        return $this->verify($token)?->id;
    }

    public function verify(string $token): ?Identity
    {
        // Every column, so a table without scopes, from before 0.12, still works.
        $row = $this->db->selectOne('select * from api_tokens where hash = ?', [hash('sha256', $token)]);

        if ($row === null) {
            return null;
        }

        $this->db->execute('update api_tokens set last_used_at = ? where id = ?', [gmdate('Y-m-d H:i:s'), $row['id']]);

        return new Identity($row['user_id'], scopes: Identity::parseScopes($row['scopes'] ?? null));
    }

    /**
     * Revoke a token; returns false when it didn't exist.
     */
    public function revoke(string $token): bool
    {
        return $this->db->execute('delete from api_tokens where hash = ?', [hash('sha256', $token)]) > 0;
    }
}
