<?php

namespace Legaci\Auth;

use Legaci\Container\Container;
use LogicException;

/**
 * Decides what the signed-in user may do. An ability is a named check that
 * returns true to allow; anything else denies. Modules declare theirs:
 *
 *     protected array $abilities = [
 *         'users.delete' => [UserAbilities::class, 'delete'],
 *         'reports.export' => CanExportReports::class,
 *     ];
 *
 * and routes require them with #[Can('users.delete')], or code asks with
 * $gate->authorize('users.delete', ['id' => $id]). A check receives the
 * signed-in user (loaded from config('auth.user'), matched by type), the
 * arguments by name, and anything else from the container, such as Auth for
 * a JWT's claims:
 *
 *     final class UserAbilities
 *     {
 *         public function delete(User $user, int $id): bool
 *         {
 *             return $user->owner && $user->id !== $id;
 *         }
 *     }
 *
 * A guest has no abilities. The Gate keeps only the checks, never a user,
 * so one instance serves every request in a long-running worker.
 */
class Gate
{
    /** @var array<string, callable|class-string|array{class-string, string}> */
    protected array $abilities = [];

    public function __construct(protected Container $container)
    {
    }

    /**
     * @param  callable|class-string|array{class-string, string}  $check  A callable, an invokable class, or [class, method]
     */
    public function define(string $ability, callable|string|array $check): void
    {
        if (isset($this->abilities[$ability])) {
            throw new LogicException("Ability [$ability] is already defined. Ability names are shared by every module, so each must be unique.");
        }

        $this->abilities[$ability] = $check;
    }

    public function has(string $ability): bool
    {
        return isset($this->abilities[$ability]);
    }

    /**
     * @param  array<string, mixed>  $arguments  Passed to the check by name, such as ['id' => 42]
     */
    public function allows(string $ability, array $arguments = []): bool
    {
        return $this->decide($ability, $arguments) === true;
    }

    public function denies(string $ability, array $arguments = []): bool
    {
        return ! $this->allows($ability, $arguments);
    }

    /**
     * Continue only when the user has the ability: a guest gets
     * AuthenticationException (401), and a user without it
     * AuthorizationException (403).
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    public function authorize(string $ability, array $arguments = []): void
    {
        match ($this->decide($ability, $arguments)) {
            true => null,
            false => throw new AuthorizationException($ability),
            null => throw AuthenticationException::missing(),
        };
    }

    /**
     * True or false for a signed-in user, and null for a guest.
     */
    protected function decide(string $ability, array $arguments): ?bool
    {
        $check = $this->abilities[$ability] ?? throw new LogicException("Ability [$ability] is not defined. Define it in a module's \$abilities or with Gate::define().");
        $auth = $this->container->make(Auth::class);

        if (! $auth->check()) {
            return null;
        }

        if ($this->container->make('config')->get('auth.user') !== null) {
            // A token whose user was deleted has no abilities.
            if (($arguments['user'] = $auth->user()) === null) {
                return false;
            }
        }

        if (is_string($check)) {
            $check = $this->container->make($check);
        }

        return $this->container->call($check, $arguments) === true;
    }
}
