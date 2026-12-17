# Legaci

Legaci is an API-first PHP framework built on Symfony components: HttpFoundation for requests and responses, Routing for matching and URL generation, Console for the `legaci` command-line tool, and Dotenv for configuration.

Code is organised by feature, controllers declare their own routes with attributes, and every response and error is JSON by default.

This repository is the framework package, `legaci/framework`. To start a new API, use the starter app at [legaciphp/legaci](https://github.com/legaciphp/legaci).

## Packages

| Package | Repository | Contents |
| --- | --- | --- |
| `legaci/framework` | [legaciphp/framework](https://github.com/legaciphp/framework) | The framework (`Legaci\` namespace) |
| `legaci/legaci` | [legaciphp/legaci](https://github.com/legaciphp/legaci) | The starter app |

## Controllers

Group each feature's code in its own folder under `app/`. Any `*Controller.php` class there can declare routes on its public methods:

```php
namespace App\Users;

use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;

final class UserController
{
    #[Get('/users/{id}', name: 'users.show', where: ['id' => '[0-9]+'])]
    public function show(int $id, UserRepository $users): array
    {
        return $users->find($id);
    }

    #[Post('/users', name: 'users.store', middleware: 'auth')]
    public function store(Request $request, UserRepository $users): array
    {
        return $users->create($request->all());
    }
}
```

Turn on discovery in `bootstrap/app.php`:

```php
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(controllers: __DIR__.'/../app', health: '/up')
    ->create();
```

Route parameters and container services are injected by name and type. Actions return arrays or objects (sent as JSON), `null` (204 No Content), a string (plain text), or any Symfony `Response`. `abort(404)` ends a request with a JSON error.

A routes file is optional. Pass `routes: __DIR__.'/../routes/api.php'` and register routes on the `$router` variable it receives.

## Input and output classes

An input class describes a request body with its constructor. Type a controller parameter with it, and Legaci builds it from the request and validates it before the method runs:

```php
use Legaci\Http\Input;
use Legaci\Validation\Rules\{Email, Length, ListOf};

final class CreateOrderInput implements Input
{
    public function __construct(
        #[Length(min: 2, max: 50)] public string $name,
        #[Email] public string $email,
        public AddressInput $address,                                // nested input
        #[ListOf(LineItemInput::class)] #[Length(min: 1)] public array $items,
        public Plan $plan = Plan::Free,                               // backed enum
        public ?DateTimeImmutable $deliverOn = null,                  // ISO 8601
    ) {
    }
}

final class OrderController
{
    #[Post('/orders', name: 'orders.store', status: 201)]
    public function store(CreateOrderInput $order, Orders $orders): OrderOutput
    {
        $placed = $orders->place($order);

        return new OrderOutput(id: $placed->id, plan: $placed->plan, placedAt: $placed->createdAt);
    }
}
```

A field is required unless it's nullable or has a default. JSON values must already have the right type, while numbers and booleans sent as strings, as in query strings, are converted. Unknown fields are ignored. The rules are `Length`, `Min`, `Max`, `Email`, `Url`, and `Pattern`; write your own by implementing `Legaci\Validation\Rules\Rule`.

Invalid input ends the request with a 422 response listing every error by field path:

```json
{
    "message": "The given data was invalid.",
    "errors": {
        "email": ["Must be a valid email address."],
        "items.1.quantity": ["Must be at least 1."]
    }
}
```

Output classes need no base class. Return any object, and its public properties become JSON: backed enums become their value, dates become ISO 8601 strings, and nested objects and lists convert the same way.

### Field names

By default, JSON fields use the property names as declared. Set `'field_case' => 'snake'` in `config/app.php` to use snake_case for every input and output class, so `$deliverOn` reads and writes `deliver_on`, and validation errors use the same names. `#[Field('zip')]` on a property sets one field's name explicitly. Array keys are data, so they keep their names.

## OpenAPI

Legaci generates an OpenAPI 3.1 document from your routes, so the docs can't drift from the code:

- Input classes become request bodies, or query parameters on GET and DELETE routes.
- Return types become responses, using the route's status code, or 204 for `void`.
- Validation rules become schema constraints: `Length` is `minLength` or `minItems`, `Min` is `minimum`, `Email` is `format: email`, and so on.
- Fields are required exactly when the validator requires them, and names follow `field_case`.
- Routes that take input also document their 400 and 422 error responses.
- Each operation is tagged with its feature folder (`App\Users\UserController` is `Users`), named by its route name, and summarised by the first line of the method's doc comment.

Serve it from a route, or export it:

```php
->withRouting(controllers: __DIR__.'/../app', openapi: '/openapi.json')
```

```bash
php legaci openapi:export --output=openapi.json
```

Some things can't be described from types alone: arrays without `#[ListOf]`, actions without a return type, and custom rules appear as unconstrained schemas.

## TypeScript client

`php legaci sdk:typescript --output=sdk/client.ts` writes a typed client for your API, generated from the same OpenAPI document. It's one file with no dependencies, uses `fetch`, and runs in browsers, Node, Deno, and Bun:

```ts
import { Client, ValidationError } from './sdk/client.ts';

const api = new Client({ baseUrl: 'https://api.example.com', headers: { Authorization: `Bearer ${token}` } });

const order = await api.ordersStore({ name: 'Ada', email: 'ada@example.com', address: { postcode: 'SW1A 1AA' }, items: [] });

try {
    await api.ordersStore({ name: 'A', email: 'nope', address: { postcode: 'x' }, items: [] });
} catch (e) {
    if (e instanceof ValidationError) console.log(e.errors); // { name: ['Must be at least 2 characters.'], ... }
}
```

Each schema becomes an interface or type, and each route a method named after its route name (`orders.store` is `ordersStore`). Path parameters come first, then the request body, then query parameters. Other error statuses throw `ApiError` with `status` and the parsed `body`.

Date-time fields in responses arrive as `Date` objects, including inside nested objects and lists. Date fields in input accept a `Date`, sent as an ISO 8601 string in UTC, or a string. For a date-only field, such as a delivery day, send a string like `'2026-12-24'`: a `Date` made at local midnight can fall on the previous day in UTC.

## Middleware

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->append(TrimStrings::class);
    $middleware->alias(['role' => EnsureRole::class]);
})
```

Middleware implements `handle(Request $request, Closure $next, string ...$parameters)`; `'role:admin,editor'` passes `admin` and `editor`.

## Services

The container builds any class and its dependencies without registration. Bind interfaces and shared services in a service provider's `register()` method with `bind()` (a new instance each time), `singleton()` (one for the app's lifetime), or `scoped()` (one per request), and list providers in `bootstrap/providers.php`. There are no facades: inject what a class needs.

## Deploying

Run `php legaci optimize` when you deploy. It writes `bootstrap/cache/routes.php`, which holds every discovered controller route and the compiled route matcher, so a request no longer scans `app/` or compiles routes. OPcache keeps the file in memory. This matters most under PHP-FPM or FrankenPHP's classic mode, where the app boots on every request; on one CPU it roughly tripled throughput for a 64-route app.

While the cache exists, new or changed controllers aren't picked up, so don't run it in development, and run `php legaci optimize:clear` if you did. Routes defined in code, such as the health check or a routes file, are still checked against the cache, and the routes recompile when they differ.

## Long-running workers

Legaci runs in [FrankenPHP](https://frankenphp.dev)'s worker mode, where the app boots once and stays in memory to serve many requests. The starter app's `public/index.php` detects worker mode by itself, so on your server you only start FrankenPHP with it as the worker:

```bash
frankenphp php-server --root public --worker public/index.php
```

Set `MAX_REQUESTS` to restart each worker after that many requests, as a guard against slow memory leaks in your own code or libraries.

Set `LEGACI_FRESH_APP=1` to boot a new app after every request, so no service, config change, or cached value outlives a request. Use it to run code that isn't yet known to be worker-safe: it still skips PHP's per-request startup, at about half the throughput of the default mode. Between requests the worker collects garbage only once enough cycles build up, and resets the peak memory figure that `memory_get_peak_usage()` reports.

After each request, Legaci:

- forgets the request and services bound with `scoped()`
- calls `reset()` on every resolved service that implements `Legaci\Container\Resettable`
- restores config, the timezone, and the locale if the request changed them

Singletons stay in memory between requests. Bind anything that holds per-request data as scoped, and make a singleton `Resettable` when it should stay built but drop what it collected, such as a memoised lookup:

```php
$this->app->scoped(CurrentUser::class);   // one per request
$this->app->singleton(PriceList::class);  // one per worker, shared by every request

final class ExchangeRates implements Resettable
{
    private array $memo = [];

    public function reset(): void
    {
        $this->memo = [];
    }
}
```

Static properties and `static` variables also survive between requests, and Legaci can't reset them, so don't keep per-request data in them. Avoid `setlocale()` too: PHP keeps the locale per process, not per thread, so under FrankenPHP a change can reach requests running at the same moment on other threads before Legaci restores it. Pass a locale to the function that needs it instead, such as `IntlDateFormatter`.

### Testing for leaks

`Legaci\Testing\ChecksWorkerIsolation` checks that a request leaves nothing behind that changes the next one. It sends the second request to a fresh app, then sends both through one shared app as a worker would, and fails if the second request's response differs:

```php
use Legaci\Testing\ChecksWorkerIsolation;

class IsolationTest extends TestCase
{
    use ChecksWorkerIsolation;

    protected function createApplication(): Application
    {
        return require __DIR__.'/../../bootstrap/app.php';
    }

    public function test_users_do_not_see_each_other(): void
    {
        $this->assertRequestsAreIsolated(
            $this->request('/me', ['Authorization' => 'Bearer ada-token']),
            $this->request('/me', ['Authorization' => 'Bearer grace-token']),
        );
    }
}
```

Use endpoints with deterministic responses: a timestamp or random ID in the body makes the comparison fail.

## The `legaci` tool

Command classes in `app/Console/Commands` are discovered automatically:

```php
class SendReport extends Command
{
    protected string $signature = 'report:send {user : The user ID} {--queue=default}';

    public function handle(ReportMailer $mailer): int { /* ... */ }
}
```

Built in: `serve`, `route:list`, and `make:controller Users/UserController`.

## Tests

```bash
composer test
```
