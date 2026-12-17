<?php

namespace Legaci\Routing;

use Closure;

/**
 * Collects group attributes fluently:
 * Route::prefix('admin')->name('admin.')->middleware('auth')->group(...).
 */
class RouteRegistrar
{
    protected array $attributes = [];

    public function __construct(protected Router $router)
    {
    }

    public function prefix(string $prefix): static
    {
        $this->attributes['prefix'] = $prefix;

        return $this;
    }

    public function name(string $name): static
    {
        $this->attributes['as'] = $name;

        return $this;
    }

    public function middleware(string|array $middleware): static
    {
        $this->attributes['middleware'] = [...($this->attributes['middleware'] ?? []), ...(array) $middleware];

        return $this;
    }

    public function group(Closure|string $routes): void
    {
        $this->router->group($this->attributes, $routes);
    }
}
