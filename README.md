# Legaci

Legaci is an API-first PHP framework. It takes Laravel's developer experience (an autowiring container, service providers, expressive routing, middleware, an Artisan-style console) and builds it on Symfony components: HttpFoundation for requests and responses, Routing for matching and URL generation, Console for commands, and Dotenv for configuration.

Every response and every error is JSON by default.

## Quick start

```bash
composer install
cp .env.example .env
php artisan serve
curl http://127.0.0.1:8000/
```

## Layout

| Path | Purpose |
| --- | --- |
| `app/` | Your application code (`App\` namespace): controllers, providers, commands |
| `bootstrap/app.php` | Configures the application: routes, middleware, providers |
| `bootstrap/providers.php` | Service providers to register |
| `config/` | Config files, read with `config('app.name')` |
| `routes/api.php` | HTTP routes |
| `routes/console.php` | Closure commands |
| `public/index.php` | HTTP front controller |
| `artisan` | Console entry point |
| `src/Legaci/` | The framework itself (`Legaci\` namespace) |

## Routing

```php
use Legaci\Support\Facades\Route;

Route::get('/users/{id}', [UserController::class, 'show'])->name('users.show')->whereNumber('id');

Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    Route::delete('/posts/{post}', DeletePostController::class)->name('posts.destroy');
});
```

Actions return arrays or `JsonSerializable` objects (sent as JSON), `null` (204 No Content), a string (plain text), or any Symfony `Response`. Route parameters and container services are injected by name and type. `abort(404)` ends a request with a JSON error.

## Middleware

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->append(TrimStrings::class);
    $middleware->alias(['role' => EnsureRole::class]);
})
```

Middleware implements `handle(Request $request, Closure $next, string ...$parameters)`; `'role:admin,editor'` passes `admin` and `editor`.

## Console

Commands in `app/Console/Commands` are discovered automatically. Define them with a Laravel-style signature:

```php
class SendReport extends Command
{
    protected string $signature = 'report:send {user : The user ID} {--queue=default}';

    public function handle(ReportMailer $mailer): int { /* ... */ }
}
```

Built in: `serve`, `route:list`, `make:controller`.

## Tests

```bash
composer test
```
