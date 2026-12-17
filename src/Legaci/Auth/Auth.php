<?php

namespace Legaci\Auth;

use Legaci\Config\Repository;
use Legaci\Database\Connection;
use LogicException;

/**
 * The authenticated user of the current request. It is scoped, so a
 * long-running worker builds a new one for every request and one user can
 * never see another's session. Type-hint it in a controller:
 *
 *     #[Get('/me', middleware: 'auth')]
 *     public function me(Auth $auth): User
 *     {
 *         return $auth->user();
 *     }
 *
 * user() loads the row from config('auth.table'), "users" by default, into
 * the class in config('auth.user').
 */
class Auth
{
    protected int|string|null $id = null;

    protected ?object $user = null;

    public function __construct(protected Connection $db, protected Repository $config)
    {
    }

    /**
     * Mark a user as authenticated for the rest of this request.
     */
    public function login(int|string $id): void
    {
        $this->id = $id;
        $this->user = null;
    }

    public function check(): bool
    {
        return $this->id !== null;
    }

    public function id(): int|string|null
    {
        return $this->id;
    }

    /**
     * The authenticated user, loaded once per request, or null for a guest.
     */
    public function user(): ?object
    {
        if ($this->id === null) {
            return null;
        }

        $class = $this->config->get('auth.user') ?? throw new LogicException('Set the user class in config/auth.php under [user] to load users.');
        $table = str_replace('"', '""', $this->config->get('auth.table', 'users'));

        return $this->user ??= $this->db->fetchOne($class, "select * from \"$table\" where id = ?", [$this->id]);
    }
}
