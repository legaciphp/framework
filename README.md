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

Route parameters and container services are injected by name and type. Actions return arrays or `JsonSerializable` objects (sent as JSON), `null` (204 No Content), a string (plain text), or any Symfony `Response`. `abort(404)` ends a request with a JSON error.

A routes file is optional. Pass `routes: __DIR__.'/../routes/api.php'` and register routes on the `$router` variable it receives.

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

The container builds any class and its dependencies without registration. Bind interfaces and shared services in a service provider's `register()` method, and list providers in `bootstrap/providers.php`. There are no facades: inject what a class needs.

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
