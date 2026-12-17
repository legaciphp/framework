<?php

namespace Tests\Feature;

use Legaci\Container\Container;
use Legaci\Container\Resettable;
use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;

class CurrentUser
{
    public function __construct(public Request $request)
    {
    }

    public function name(): ?string
    {
        return $this->request->headers->get('X-User');
    }
}

class RequestCounter
{
    public int $count = 0;
}

class MemoisedLookup implements Resettable
{
    /** @var array<string, string> */
    public array $memo = [];

    public function reset(): void
    {
        $this->memo = [];
    }
}

/**
 * Sends several requests through one booted application, as a long-running
 * worker does, and checks that no request sees another's state.
 */
class WorkerTest extends TestCase
{
    protected Application $app;

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir().'/legaci-worker-test');
        $this->app->scoped(CurrentUser::class);
        $this->app->singleton(RequestCounter::class);
        $this->app->singleton(MemoisedLookup::class);

        $router = $this->app->make(Router::class);
        $router->get('/me', fn (CurrentUser $user, RequestCounter $counter) => ['user' => $user->name(), 'request' => ++$counter->count]);
        $router->get('/memo/{key}', function (string $key, MemoisedLookup $lookup) {
            $lookup->memo[$key] = 'seen';

            return array_keys($lookup->memo);
        });
        $router->get('/php-settings', function () {
            $before = ['timezone' => date_default_timezone_get(), 'locale' => setlocale(LC_ALL, 0)];
            date_default_timezone_set('Asia/Tokyo');
            setlocale(LC_ALL, 'C');

            return $before;
        });
        $router->get('/config', function () {
            $before = config('app.name');
            config(['app.name' => 'Changed by a request']);

            return ['name' => $before];
        });
    }

    protected function get(string $uri, array $headers = []): array
    {
        $request = Request::create($uri);
        $request->headers->add($headers);

        return json_decode($this->app->make(Kernel::class)->handle($request)->getContent(), true);
    }

    public function test_scoped_services_are_rebuilt_for_each_request_while_singletons_persist(): void
    {
        $this->assertSame(['user' => 'ada', 'request' => 1], $this->get('/me', ['X-User' => 'ada']));
        $this->assertSame(['user' => 'grace', 'request' => 2], $this->get('/me', ['X-User' => 'grace']));
        $this->assertSame(['user' => null, 'request' => 3], $this->get('/me'));
    }

    public function test_config_changed_during_a_request_is_restored_afterwards(): void
    {
        config(['app.name' => 'Legaci']);

        $this->assertSame(['name' => 'Legaci'], $this->get('/config'));
        $this->assertSame(['name' => 'Legaci'], $this->get('/config'));
    }

    public function test_resettable_singletons_are_reset_after_each_request_but_kept(): void
    {
        $lookup = $this->app->make(MemoisedLookup::class);

        $this->assertSame(['ada'], $this->get('/memo/ada'));
        $this->assertSame(['grace'], $this->get('/memo/grace'));
        $this->assertSame($lookup, $this->app->make(MemoisedLookup::class));
    }

    public function test_timezone_and_locale_changed_during_a_request_are_restored(): void
    {
        $first = $this->get('/php-settings');
        $second = $this->get('/php-settings');

        $this->assertSame('UTC', $first['timezone']);
        $this->assertSame($first, $second);
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertNotSame('C', setlocale(LC_ALL, 0));
    }

    public function test_the_request_is_forgotten_after_it_is_handled(): void
    {
        $this->get('/me', ['X-User' => 'ada']);

        $this->assertFalse($this->app->bound(Request::class));
    }

    public function test_scoped_instances_are_shared_within_one_request(): void
    {
        $container = new Container();
        $container->scoped(RequestCounter::class);

        $first = $container->make(RequestCounter::class);
        $this->assertSame($first, $container->make(RequestCounter::class));

        $container->forgetScopedInstances();
        $this->assertNotSame($first, $container->make(RequestCounter::class));
    }
}
