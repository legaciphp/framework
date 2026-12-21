# Upgrading

What to change in your app for each release that needs it. [CHANGELOG.md](CHANGELOG.md) lists everything else.

## From 0.2 to 0.3

Require the new version in your app's `composer.json` and run `composer update`:

```json
"legaci/framework": "^0.3"
```

### Clients read `detail` from errors

Errors are now [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problems, sent as `application/problem+json`. A client that read `message` from an error body reads `detail` instead, and `title` when there's no detail:

```json
{"type": "about:blank", "title": "Not Found", "status": 404, "detail": "Order not found."}
```

Validation errors keep their `errors` object beside these. Regenerate a TypeScript client with `php legaci sdk:typescript`; its `ApiError` already reads the new shape. If you render errors yourself in a `Handler` subclass, nothing changes for you.

### Add the new config files and migrations

0.3 adds CORS, logging, a cache, storage disks, queues, and mail. Without config files they use their defaults: CORS off, logs in `storage/logs/legaci.log`, an in-process cache, the `local` disk, a database queue, and mail written to the log. Copy these from the [0.3 starter](https://github.com/legaciphp/legaci/tree/v0.3.0) to see and change their settings:

- `config/cors.php`, `config/logging.php`, `config/cache.php`, `config/storage.php`, `config/queue.php`, and `config/mail.php`
- the new lines in `.env.example`

The starter's `config/cache.php` uses the database store, which every worker and server shares, and the queue uses the database unless set to `sync`. Both need tables, so copy these migrations and run `php legaci migrate`:

- `database/migrations/2026_12_19_000000_create_cache_entries.sql`
- `database/migrations/2026_12_19_000001_create_jobs.sql`

Rate limits keep their counts in the cache, so with the database store, `#[RateLimit]` needs the cache table too.

`php legaci migrate:rollback` undoes only migrations with a `-- down` section. To roll back the starter's users and tokens migrations, add the `-- down` sections the 0.3 starter gave them.

### Versioned routes move and get new names

Only if you set `app.versions`: every controller route is then served once per version, under `/v1`, `/v2`, and so on, and its name starts with its version, as in `v2.notes.show`. `url('notes.show')` still finds the latest version. Without `app.versions`, routes keep their paths and names.

### Subclasses of `Connection`

`Connection::quote()` is now public. A subclass that overrides it as `protected` must make its override public.

## From 0.3 to 0.4

Require `"legaci/framework": "^0.4"` in your app's `composer.json` and run `composer update`. Nothing breaks. On MySQL or Postgres, copy the starter's `.mysql.sql` or `.pgsql.sql` migration files next to their `.sql` files before you run `php legaci migrate` on a new database; the shared files are written for SQLite.

## From 0.4 to 0.5

Require `"legaci/framework": "^0.5"` in your app's `composer.json` and run `composer update`. Nothing breaks. Two things behave differently:

- Every successful `GET` now carries an `ETag`, and a request with a matching `If-None-Match` gets a 304 with no body. A client that sends `If-None-Match` itself must handle the 304; browsers already do.
- The framework now requires `symfony/http-client`, which `composer update` installs, to deliver webhooks.

To send webhooks to a receiver on your own machine, copy `config/webhooks.php` from the [0.5 starter](https://github.com/legaciphp/legaci/tree/v0.5.0) and set `WEBHOOKS_ALLOW_PRIVATE_NETWORKS=true` in `.env`.

## From 0.5 to 0.6

Require `"legaci/framework": "^0.6"` in your app's `composer.json` and run `composer update`. Nothing breaks.

To run scheduled tasks, including the framework's hourly prune of expired cache entries, have cron run `php legaci schedule:run` every minute on one or more servers, or keep `php legaci schedule:work` running where cron isn't available. Until then, nothing scheduled runs, as before.

## From 0.6 to 0.7

Require `"legaci/framework": "^0.7"` in your app's `composer.json` and run `composer update`. Nothing breaks unless your own code calls `Queue::delete()` or `Queue::release()`: pass them the job array `reserve()` returned instead of its ID.

To use Redis for the cache or the queue, install the phpredis extension, copy `config/redis.php` from the [0.7 starter](https://github.com/legaciphp/legaci/tree/v0.7.0), and set `REDIS_URL` with `CACHE_STORE=redis` or `QUEUE_CONNECTION=redis` in `.env`. Jobs already waiting in the `jobs` table stay there, so let a database worker finish them before you switch the queue.

## From 0.7 to 0.8

Require `"legaci/framework": "^0.8"` in your app's `composer.json` and run `composer update`, which also installs `open-telemetry/api`. Nothing breaks unless you subclass `Http\Kernel` with your own constructor: it now takes a `Telemetry\Telemetry` after the middleware, so add it to yours and pass it on.

To send traces and metrics, run `composer require open-telemetry/sdk open-telemetry/exporter-otlp` and set `OTEL_PHP_AUTOLOAD_ENABLED=true`, `OTEL_SERVICE_NAME`, and `OTEL_EXPORTER_OTLP_ENDPOINT` in the environment. Under FrankenPHP, set them for the worker, such as with `env` in the Caddyfile.

## From 0.8 to 0.9

Require `"legaci/framework": "^0.9"` in your app's `composer.json` and run `composer update`. Nothing breaks.

To add the readiness route, pass `ready: '/ready'` to `withRouting()` in `bootstrap/app.php`, and point your load balancer's or orchestrator's readiness probe at it. Keep `/up` as the liveness probe.

If tracing is on, upgrade queue workers before web servers. Jobs queued with tracing on now carry their trace context, and a 0.8 worker can't read them; it would fail them, and `php legaci queue:retry` runs them again once the workers are on 0.9.

## From 0.9 to 0.10

Require `"legaci/framework": "^0.10"` in your app's `composer.json` and run `composer update`. Nothing breaks: an action that returned a generator before would have been sent as a JSON object, and now streams instead.

Regenerate your TypeScript client with `php legaci sdk:typescript` to get methods for streaming routes.

## From 0.10 to 0.11

Require `"legaci/framework": "^0.11"` in your app's `composer.json` and run `composer update`.

### Numbers and booleans answer as JSON

An action declared to return `int`, `float`, or `bool` now answers with `application/json`, such as `42` or `false`, instead of `text/plain`. A number's body reads the same, but `true` and `false` were `1` and an empty body before. Regenerate your TypeScript client with `php legaci sdk:typescript`: these methods now return `number` or `boolean`, not `string`. Actions that return a `string` are unchanged.

### Subclasses of Connection or RowMapper

`Connection::fetch()`, `fetchOne()`, `fetchPage()`, and `mapRow()` take a new last parameter, `array $with = []`, and `RowMapper::map()` takes `array $relations = []`. If your app extends either class and overrides these methods, add the parameter to your overrides.

## From 0.11 to 0.12

Require `"legaci/framework": "^0.12"` in your app's `composer.json` and run `composer update`. Apps without `config/tenancy.php` and tokens without scopes work as before.

### Subclasses of Authenticate

`Legaci\Auth\Authenticate`'s constructor takes a third parameter, `Tenancy $tenancy`, so the `auth` middleware can check tenant membership. If your app extends it with its own constructor, add the parameter and pass it to the parent.

## From 0.12 to 0.13

Require `"legaci/framework": "^0.13"` in your app's `composer.json` and run `composer update`. Apps without multi-tenancy need no changes.

### Tenants' cache entries and files

While a tenant is set, the cache and disks now keep each tenant's entries and files apart. Files written for a tenant on 0.12 are at the disk's root, so move them under `tenants/{id}/`, or read them through `$disk->shared()`. Cache entries written for a tenant on 0.12 read as missing, and rebuild themselves; values every tenant should see need `$cache->shared()`.

### Subclasses of Throttle

`Legaci\Http\Throttle`'s constructor takes a third parameter, `Tenancy $tenancy`. If your app extends it with its own constructor, add the parameter and pass it to the parent.

## From 0.13 to 0.14

Require `"legaci/framework": "^0.14"` in your app's `composer.json` and run `composer update`. Nothing breaks. Regenerate your TypeScript client with `php legaci sdk:typescript` to get typed sort keys; the client now exports a `Sort` type, so rename any schema of your own called `Sort`.

## From 0.14 to 0.15

Require `"legaci/framework": "^0.15"` in your app's `composer.json` and run `composer update`.

### PHP's own #[\Deprecated] on a route

A route action, or its controller, with any attribute named `Deprecated` other than `Legaci\Routing\Attributes\Deprecated`, such as PHP 8.4's `#[\Deprecated]`, now throws when its routes are registered, since it would deprecate nothing. Import Legaci's attribute instead, which deprecates the route for clients.

### Generated clients

Regenerate your TypeScript client with `php legaci sdk:typescript`. Methods of a deprecated API version now say in their `@deprecated` note when it was deprecated and when it goes away.
