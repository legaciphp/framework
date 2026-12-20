<?php

namespace Legaci\Core;

use Closure;
use InvalidArgumentException;
use Legaci\Health\Health;
use Legaci\Http\Middleware;
use Legaci\Http\Request;
use Legaci\Modules\Modules;
use Legaci\OpenApi\Generator;
use Legaci\Routing\ApiVersions;
use Legaci\Routing\Router;
use Symfony\Component\HttpFoundation\JsonResponse;

class ApplicationBuilder
{
    public function __construct(protected Application $app)
    {
    }

    /**
     * Register routes once the application has booted.
     *
     * $controllers is a directory inside app/ whose *Controller.php classes
     * declare routes with attributes. $routes is an optional file of routes
     * defined in code. Both get the "api" middleware group and $prefix.
     * $health registers a GET route that answers {"status": "ok"} as long
     * as PHP runs, for liveness probes. $ready registers a GET route that
     * runs the Health checks and answers 503 when any fails, for readiness
     * probes and load balancers. $openapi registers a GET route that serves
     * the OpenAPI document. With
     * ->withModules(), each module's controllers are discovered too, under
     * the module's own prefix and host.
     */
    public function withRouting(?string $controllers = null, ?string $routes = null, ?string $health = null, string $prefix = '', ?string $openapi = null, ?string $ready = null): static
    {
        $this->app->booted(function (Router $router) use ($controllers, $routes, $health, $prefix, $openapi, $ready) {
            if ($health !== null) {
                $router->get($health, fn () => ['status' => 'ok'])->name('health');
            }

            if ($ready !== null) {
                $router->get($ready, function (Health $health) {
                    $checks = $health->run();
                    $ok = ! in_array(false, $checks, true);

                    // Which check failed is public; why is only in the log.
                    return new JsonResponse(
                        ['status' => $ok ? 'ok' : 'failing', 'checks' => array_map(fn (bool $passed) => $passed ? 'ok' : 'failing', $checks)],
                        $ok ? 200 : 503,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('ready');
            }

            if ($openapi !== null) {
                // ?version=v1 serves an older API version's document; the latest by default.
                $router->get($openapi, function (Generator $generator, ApiVersions $versions, Request $request) {
                    $version = $request->query->get('version');

                    return $version === null || in_array($version, $versions->all(), true)
                        ? $generator->generate($version)
                        : abort(404, "There is no API version [$version].");
                })->name('openapi');
            }

            if (is_file($cache = $this->app->routeCachePath())) {
                $router->loadCache(require $cache);
            }

            $router->group(['middleware' => 'api', 'prefix' => $prefix, 'versioned' => true], function (Router $router) use ($controllers, $routes) {
                if ($controllers !== null) {
                    $router->discover($controllers, $this->namespaceFor($controllers));
                }

                if ($routes !== null) {
                    $router->group([], $routes);
                }

                $modules = $this->app->bound(Modules::class) ? $this->app->make(Modules::class) : null;

                foreach ($modules?->all() ?? [] as $module) {
                    $domain = $modules->domainOf($module);

                    $router->group(['prefix' => $domain->prefix(), 'host' => $domain->host(), 'middleware' => $domain->middleware()], fn (Router $router) => $router->group(
                        ['prefix' => $module->prefix(), 'host' => $module->host(), 'middleware' => $module->middleware()],
                        fn (Router $router) => $router->discover($module->path('src'), $module->namespace()),
                    ));
                }
            });
        });

        return $this;
    }

    /**
     * Build the app from domains and their modules: each folder in
     * $directory (default domains/) is a domain, and each folder inside it
     * with a src/<Name>Module.php class is a module.
     */
    public function withModules(?string $directory = null): static
    {
        $this->app->instance(Modules::class, new Modules(rtrim($directory ?? $this->app->basePath('domains'), '\\/')));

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

    /**
     * Map a directory inside app/ to its namespace under App\.
     */
    protected function namespaceFor(string $directory): string
    {
        $appPath = realpath($this->app->path());
        $resolved = realpath($directory);

        if ($appPath === false || $resolved === false || ! str_starts_with($resolved.DIRECTORY_SEPARATOR, $appPath.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException("Controller directory [$directory] must be inside [{$this->app->path()}].");
        }

        $relative = trim(substr($resolved, strlen($appPath)), DIRECTORY_SEPARATOR);

        return rtrim('App\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative), '\\');
    }
}
