<?php

namespace Legaci\Auth;

use Legaci\Support\ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request: a worker must never carry one request's user into the next.
        $this->app->scoped(Auth::class);

        // Holds only ability checks; each check reads the current request's user.
        $this->app->singleton(Gate::class);

        // Stateless: one per worker, built on first use from config.
        $this->app->singleton(Jwt::class, function ($app) {
            $config = $app->make('config')->get('auth.jwt', []);

            return new Jwt((string) ($config['secret'] ?? ''), $config['algorithm'] ?? 'HS256', $config['ttl'] ?? 3600, $config['leeway'] ?? 0);
        });

        $this->app->bind(TokenVerifier::class, fn ($app) => match ($kind = $app->make('config')->get('auth.tokens', 'database')) {
            'database' => $app->make(Tokens::class),
            'jwt' => $app->make(Jwt::class),
            default => $app->make($kind),
        });
    }
}
