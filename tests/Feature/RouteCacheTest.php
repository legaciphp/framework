<?php

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;

class RouteCacheTest extends TestCase
{
    protected string $fixture = __DIR__.'/../Fixtures/app';

    protected function tearDown(): void
    {
        @unlink($this->fixture.'/bootstrap/cache/routes.php');
    }

    protected function router(): Router
    {
        return (new Application(sys_get_temp_dir().'/legaci-route-cache-test'))->make(Router::class);
    }

    protected function send(Router $router, string $uri): string
    {
        return $router->dispatch(Request::create($uri))->getContent();
    }

    public function test_a_loaded_cache_replaces_scanning_the_controller_directory(): void
    {
        $source = $this->router();
        $source->discover($this->fixture.'/app', 'App');
        $cache = $source->cache();

        $cached = $this->router();
        $cached->loadCache($cache);
        // Scanning a missing directory would throw, so this only works from the cache.
        $cached->discover('/does/not/exist', 'App');

        $this->assertSame('{"id":42}', $this->send($cached, '/users/42'));
        $this->assertSame('/me', $cached->url('users.me', absolute: false));
    }

    public function test_routes_that_differ_from_the_cache_are_recompiled(): void
    {
        $source = $this->router();
        $source->discover($this->fixture.'/app', 'App');
        $cache = $source->cache();

        $cached = $this->router();
        $cached->loadCache($cache);
        $cached->get('/added-after-caching', fn () => 'fresh')->name('fresh');
        $cached->discover('/does/not/exist', 'App');

        $this->assertSame('fresh', $this->send($cached, '/added-after-caching'));
        $this->assertSame('{"id":7}', $this->send($cached, '/users/7'));
    }

    public function test_optimize_writes_a_cache_the_app_serves_from_and_clear_removes_it(): void
    {
        $console = (require $this->fixture.'/bootstrap/app.php')->make(ConsoleKernel::class);

        $this->assertSame(0, $console->call('optimize'));
        $this->assertFileExists($this->fixture.'/bootstrap/cache/routes.php');

        $app = require $this->fixture.'/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);

        $this->assertSame('{"id":42}', $kernel->handle(Request::create('/v1/users/42'))->getContent());
        $this->assertSame('pong', $kernel->handle(Request::create('/v1/ping'))->getContent());
        $this->assertSame('{"status":"ok"}', $kernel->handle(Request::create('/up'))->getContent());

        $this->assertSame(0, $console->call('optimize:clear'));
        $this->assertFileDoesNotExist($this->fixture.'/bootstrap/cache/routes.php');
    }
}
