<?php

namespace Legaci\Foundation;

use Closure;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Http\Middleware;
use Legaci\Routing\Router;

class ApplicationBuilder
{
    public function __construct(protected Application $app)
    {
    }

    /**
     * Load route files once the application has booted. Routes in $api get
     * the "api" middleware group and the optional $apiPrefix. $health
     * registers a GET route that answers {"status": "ok"} for uptime checks.
     */
    public function withRouting(?string $api = null, ?string $commands = null, ?string $health = null, string $apiPrefix = ''): static
    {
        $this->app->booted(function (Router $router) use ($api, $commands, $health, $apiPrefix) {
            if ($health !== null) {
                $router->get($health, fn () => ['status' => 'ok'])->name('health');
            }

            if ($api !== null) {
                $router->group(['middleware' => 'api', 'prefix' => $apiPrefix], $api);
            }

            if ($commands !== null) {
                $this->app->make(ConsoleKernel::class)->load($commands);
            }
        });

        return $this;
    }

    /**
     * Configure global middleware, middleware groups, and aliases:
     * ->withMiddleware(fn (Middleware $middleware) => $middleware->append(...)).
     */
    public function withMiddleware(Closure $callback): static
    {
        $callback($this->app->make(Middleware::class));

        return $this;
    }

    /**
     * @param  list<class-string>  $providers
     */
    public function withProviders(array $providers): static
    {
        foreach ($providers as $provider) {
            $this->app->register($provider);
        }

        return $this;
    }

    public function create(): Application
    {
        return $this->app;
    }
}
