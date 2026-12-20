<?php

namespace Legaci\Http;

use Legaci\Auth\Authenticate;
use Legaci\Auth\Authorize;
use Legaci\Auth\RequireScopes;
use Legaci\Tenancy\IdentifyTenant;

/**
 * The application's middleware configuration, set in bootstrap/app.php with
 * ->withMiddleware(). Global middleware runs on every request; groups and
 * aliases give route middleware short names.
 */
class Middleware
{
    /** @var list<string> */
    protected array $global = [];

    /** @var array<string, list<string>> */
    protected array $groups = ['api' => []];

    /** @var array<string, string> */
    protected array $aliases = ['auth' => Authenticate::class, 'scope' => RequireScopes::class, 'can' => Authorize::class, 'tenant' => IdentifyTenant::class, 'throttle' => Throttle::class, 'idempotent' => Idempotency::class];

    public function append(string|array $middleware): static
    {
        array_push($this->global, ...(array) $middleware);

        return $this;
    }

    public function prepend(string|array $middleware): static
    {
        array_unshift($this->global, ...(array) $middleware);

        return $this;
    }

    public function group(string $name, array $middleware): static
    {
        $this->groups[$name] = array_values($middleware);

        return $this;
    }

    public function appendToGroup(string $name, string|array $middleware): static
    {
        array_push($this->groups[$name], ...(array) $middleware);

        return $this;
    }

    /**
     * @param  array<string, string>  $aliases
     */
    public function alias(array $aliases): static
    {
        $this->aliases = array_merge($this->aliases, $aliases);

        return $this;
    }

    public function getGlobal(): array
    {
        return $this->global;
    }

    public function getGroups(): array
    {
        return $this->groups;
    }

    public function getAliases(): array
    {
        return $this->aliases;
    }
}
