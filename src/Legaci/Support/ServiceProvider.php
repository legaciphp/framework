<?php

namespace Legaci\Support;

use Legaci\Foundation\Application;

/**
 * Providers register bindings in register() and use other services in boot(),
 * which the application calls with dependency injection once every provider
 * has registered.
 */
abstract class ServiceProvider
{
    public function __construct(protected Application $app)
    {
    }

    public function register(): void
    {
    }
}
