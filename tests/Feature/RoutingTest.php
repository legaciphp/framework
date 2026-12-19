<?php

namespace Tests\Feature;

use Closure;
use Legaci\Core\Application;
use Legaci\Http\Exceptions\Problem;
use Legaci\Http\Kernel;
use Legaci\Http\Middleware;
use Legaci\Http\Request;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Orders\OrderController;

class UserController
{
    public function show(Request $request, int $id): array
    {
        return ['id' => $id, 'tab' => $request->input('tab', 'profile'), 'route' => $request->route()->getName()];
    }
}

class InvokableController
{
    public function __invoke(string $slug): string
    {
        return "post:$slug";
    }
}

class TagMiddleware
{
    public function handle(Request $request, Closure $next, string ...$tags): Response
    {
        $response = $next($request);
        $response->headers->set('X-Trace', trim($response->headers->get('X-Trace').','.implode('+', $tags), ','));

        return $response;
    }
}

class RoutingTest extends TestCase
{
    protected Application $app;

    protected Router $router;

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir().'/legaci-routing-test');
        $this->router = $this->app->make(Router::class);
    }

    protected function send(string $method, string $uri): Response
    {
        $request = Request::create($uri, $method);

        return $this->app->make(Kernel::class)->handle($request);
    }

    public function test_controller_receives_route_parameters_and_the_request(): void
    {
        $this->router->get('/users/{id}', [UserController::class, 'show'])->name('users.show')->whereNumber('id');

        $response = $this->send('GET', '/users/42?tab=billing');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['id' => 42, 'tab' => 'billing', 'route' => 'users.show'], json_decode($response->getContent(), true));
        $this->assertSame(404, $this->send('GET', '/users/abc')->getStatusCode());
    }

    public function test_optional_parameters_fall_back_to_the_closure_default(): void
    {
        $this->router->get('/greet/{name?}', fn (?string $name = 'stranger') => "Hello {$name}");

        $this->assertSame('Hello Ada', $this->send('GET', '/greet/Ada')->getContent());
        $this->assertSame('Hello stranger', $this->send('GET', '/greet')->getContent());
    }

    public function test_nested_groups_combine_prefixes_names_and_middleware_in_order(): void
    {
        $this->app->make(Middleware::class)->alias(['tag' => TagMiddleware::class]);

        $this->router->prefix('admin')->name('admin.')->middleware('tag:outer')->group(function (Router $router) {
            $router->group(['prefix' => 'posts', 'as' => 'posts.', 'middleware' => 'tag:inner'], function (Router $router) {
                $router->get('{slug}', InvokableController::class)->name('show')->middleware('tag:route,extra');
            });
        });

        $response = $this->send('GET', '/admin/posts/hello-world');

        $this->assertSame('post:hello-world', $response->getContent());
        // The innermost middleware sets the header first on the way out.
        $this->assertSame('route+extra,inner,outer', $response->headers->get('X-Trace'));
        $this->assertSame('/admin/posts/hello-world', $this->router->url('admin.posts.show', ['slug' => 'hello-world'], absolute: false));
    }

    public function test_routes_added_after_routes_were_compiled_still_match(): void
    {
        $this->router->get('/first', fn () => 'first');
        $this->assertSame('first', $this->send('GET', '/first')->getContent());

        $this->router->get('/second', fn () => 'second')->name('second');

        $this->assertSame('second', $this->send('GET', '/second')->getContent());
        $this->assertSame('/second', $this->router->url('second', absolute: false));
    }

    public function test_unmatched_routes_and_methods_render_http_errors(): void
    {
        $this->router->post('/orders', fn () => 'created');

        $notFound = $this->send('GET', '/nope');
        $wrongMethod = $this->send('GET', '/orders');

        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertSame(['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404], json_decode($notFound->getContent(), true));
        $this->assertSame(405, $wrongMethod->getStatusCode());
        $this->assertSame('POST', $wrongMethod->headers->get('Allow'));
        $this->assertSame(['type' => 'about:blank', 'title' => 'Method Not Allowed', 'status' => 405], json_decode($wrongMethod->getContent(), true));
    }

    public function test_typed_input_is_validated_and_output_classes_become_json(): void
    {
        $this->router->registerController(OrderController::class);

        $created = $this->app->make(Kernel::class)->handle(Request::create('/orders', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'address' => ['postcode' => 'SW1A 1AA'],
            'items' => [['sku' => 'BOOK', 'quantity' => 2]],
            'plan' => 'pro',
        ])));

        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame(
            '{"id":7,"plan":"pro","placedAt":"2026-12-17T09:30:00+00:00","address":{"postcode":"SW1A 1AA","country":"GB"},"tags":[],"meta":{}}',
            $created->getContent(),
        );

        $malformed = $this->app->make(Kernel::class)->handle(Request::create('/orders', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":'));

        $this->assertSame(400, $malformed->getStatusCode());

        $invalid = $this->app->make(Kernel::class)->handle(Request::create('/orders', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":"Ada"}'));

        $this->assertSame(422, $invalid->getStatusCode());
        $this->assertSame([
            'type' => 'about:blank',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'The given data was invalid.',
            'errors' => [
                'email' => ['This field is required.'],
                'address' => ['This field is required.'],
                'items' => ['This field is required.'],
            ],
        ], json_decode($invalid->getContent(), true));
    }

    public function test_query_string_input_is_converted_for_get_routes(): void
    {
        $this->router->registerController(OrderController::class);

        $this->assertSame('{"page":3,"plan":"free"}', $this->send('GET', '/orders?page=3&plan=free')->getContent());
        $this->assertSame(['page' => ['Must be at least 1.']], json_decode($this->send('GET', '/orders?page=0')->getContent(), true)['errors']);
    }

    public function test_abort_exceptions_and_empty_results_become_json_responses(): void
    {
        $this->router->get('/secret', fn () => abort(403, 'Nope'));
        $this->router->get('/seat', fn () => throw new Problem(409, 'https://example.com/problems/seat-taken', 'The seat is taken.', 'Seat 14C was just booked.', ['seat' => '14C', 'status' => 200, 'title' => 'Fine']));
        $this->router->get('/broken', fn () => throw new \LogicException('internal detail'));
        $this->router->delete('/orders/{id}', fn (int $id) => null);

        $secret = $this->send('GET', '/secret');
        $this->assertSame('application/problem+json', $secret->headers->get('Content-Type'));
        $this->assertSame(['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'detail' => 'Nope'], json_decode($secret->getContent(), true));

        // A Problem's extensions sit beside the standard members but can't replace them.
        $seat = $this->send('GET', '/seat');
        $this->assertSame(409, $seat->getStatusCode());
        $this->assertSame(['type' => 'https://example.com/problems/seat-taken', 'title' => 'The seat is taken.', 'status' => 409, 'detail' => 'Seat 14C was just booked.', 'seat' => '14C'], json_decode($seat->getContent(), true));

        $broken = $this->send('GET', '/broken');
        $this->assertSame(500, $broken->getStatusCode());
        $this->assertSame(['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500], json_decode($broken->getContent(), true));
        $this->assertSame(204, $this->send('DELETE', '/orders/9')->getStatusCode());
    }
}
