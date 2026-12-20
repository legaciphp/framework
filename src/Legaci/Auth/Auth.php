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

    /** @var array<string, mixed> */
    protected array $claims = [];

    /** @var list<string> */
    protected array $scopes = [];

    protected ?object $user = null;

    public function __construct(protected Connection $db, protected Repository $config)
    {
    }

    /**
     * Mark a user as authenticated for the rest of this request.
     */
    public function login(Identity|int|string $identity): void
    {
        $identity = $identity instanceof Identity ? $identity : new Identity($identity);
        $this->id = $identity->id;
        $this->claims = $identity->claims;
        $this->scopes = $identity->scopes;
        $this->user = null;
    }

    /**
     * Whether the request's token grants $scope, such as "notes:write". A
     * token issued without scopes grants them all; a guest has none.
     */
    public function hasScope(string $scope): bool
    {
        return $this->id !== null && (in_array('*', $this->scopes, true) || in_array($scope, $this->scopes, true));
    }

    /**
     * The scopes the request's token grants; ['*'] for all of them.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    /**
     * The verified token's claims, such as claim('username'); empty for
     * database tokens.
     */
    public function claim(string $name, mixed $default = null): mixed
    {
        return $this->claims[$name] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function claims(): array
    {
        return $this->claims;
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

        /** @var class-string $class */
        $class = $this->config->get('auth.user') ?? throw new LogicException('Set the user class in config/auth.php under [user] to load users.');
        $table = $this->db->quote((string) $this->config->get('auth.table', 'users'));

        return $this->user ??= $this->db->fetchOne($class, "select * from $table where id = ?", [$this->id]);
    }
}
