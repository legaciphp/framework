<?php

namespace Legaci\Auth;

use Legaci\Support\ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request: a worker must never carry one request's user into the next.
        $this->app->scoped(Auth::class);
    }
}
