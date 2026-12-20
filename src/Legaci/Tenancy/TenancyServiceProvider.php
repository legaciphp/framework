<?php

namespace Legaci\Tenancy;

use Legaci\Database\Connection;
use Legaci\Support\ServiceProvider;
use LogicException;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per worker, holding the current tenant until reset() after each request.
        $this->app->singleton(Tenancy::class, fn ($app) => new Tenancy($app->make(Connection::class), (array) $app->make('config')->get('tenancy', [])));

        // Type-hint Tenant in an action behind the "tenant" middleware.
        $this->app->bind(Tenant::class, fn ($app) => $app->make(Tenancy::class)->current()
            ?? throw new LogicException('No tenant is set; put the route behind the "tenant" middleware, or use Tenancy::run().'));
    }

    public function boot(): void
    {
        // Only apps with tenants' tables pay for scoping, or build the connection here.
        if (($this->app->make('config')->get('tenancy.tables') ?? []) !== []) {
            $this->app->make(Connection::class)->useTenancy($this->app->make(Tenancy::class));
        }
    }
}
