<?php

namespace Legaci\Auth;

use Legaci\Database\Connection;

/**
 * Issues and checks database API tokens, the default kind for the auth
 * middleware (config('auth.tokens') = "database"). A token is shown once when issued; the
 * database keeps only its SHA-256 hash, so a leaked table can't be replayed.
 * Tokens live in an "api_tokens" table with columns id, user_id, name, hash
 * (unique), created_at, and last_used_at; the starter app's first migration
 * creates it.
 */
class Tokens implements TokenVerifier
{
    public function __construct(protected Connection $db)
    {
    }

    /**
     * Create a token for a user and return it in plain text, prefixed so
     * secret scanners can spot it: "lgc_" and 40 hex characters.
     */
    public function issue(int|string $userId, string $name = 'default'): string
    {
        $token = 'lgc_'.bin2hex(random_bytes(20));

        $this->db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => $name,
            'hash' => hash('sha256', $token),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    /**
     * The ID of the user a token belongs to, or null for an unknown token.
     */
    public function userId(string $token): int|string|null
    {
        $row = $this->db->selectOne('select id, user_id from api_tokens where hash = ?', [hash('sha256', $token)]);

        if ($row === null) {
            return null;
        }

        $this->db->execute('update api_tokens set last_used_at = ? where id = ?', [gmdate('Y-m-d H:i:s'), $row['id']]);

        return $row['user_id'];
    }

    public function verify(string $token): ?Identity
    {
        $userId = $this->userId($token);

        return $userId === null ? null : new Identity($userId);
    }

    /**
     * Revoke a token; returns false when it didn't exist.
     */
    public function revoke(string $token): bool
    {
        return $this->db->execute('delete from api_tokens where hash = ?', [hash('sha256', $token)]) > 0;
    }
}
