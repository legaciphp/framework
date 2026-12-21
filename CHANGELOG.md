# Changelog

Every release of `legaci/framework`, newest first. Legaci follows [semantic versioning](https://semver.org); before 1.0, a minor release such as 0.3 may break things, and [UPGRADING.md](UPGRADING.md) says what to change. The starter app, `legaci/legaci`, is released with the same version numbers.

## 0.15.0 - 2026-12-21

### Added

- `#[Deprecated(since:, sunset:, link:)]` on a route or controller, or `->deprecated()` on a route defined in code, sends `Deprecation`, `Sunset`, and `Link` headers, marks the operation deprecated in the OpenAPI document with `x-sunset`, and marks its TypeScript client method `@deprecated` with the dates. Legaci refuses an unimported `#[Deprecated]` on a route, such as PHP's own, instead of ignoring it.
- `php legaci openapi:diff openapi.json` compares the app's OpenAPI document with an earlier one and exits with 1 when a change can break existing clients: removed routes or response fields, response fields that may now be null or missing, new required request fields or parameters, narrowed enums, types, limits, or sort keys, and newly required authentication or scopes. Removing a deprecated route after its sunset passes.

### Changed

- The TypeScript client's `@deprecated` note for a deprecated API version now gives its dates.

## 0.14.0 - 2026-12-21

### Added

- Filtering and sorting for list endpoints: `#[Filter]` and `#[Sort]` on an input class's fields declare what a list can be filtered and sorted by, and `Query::filter($input)` applies what the client sent, binding every value. Filters take `=`, `!=`, comparisons, `contains`, and `starts_with`, which ignore case and treat `%` and `_` as text, and lists match any value. A sort takes comma-separated keys with `-` for descending, refuses unknown keys with 422, and ends with the id so cursor pages stay stable. The OpenAPI document describes them, and the TypeScript client types sort keys as `Sort<"title" | "date">`.

## 0.13.0 - 2026-12-20

### Added

- Tenant-aware cache, files, rate limits, and scheduled tasks. While a tenant is set, the cache keeps its keys apart, so idempotency keys are per tenant too, and `Cache::shared()` reaches the keys every tenant shares. Disks keep its files under `tenants/{id}/`, with paths returned relative to the tenant, refuse paths with `..`, and offer `Disk::shared()`. Rate limits count each tenant's callers separately, and `#[RateLimit(..., by: 'tenant')]` caps a whole tenant. `#[Scheduled(..., eachTenant: true)]` runs a task once for every tenant, and one tenant's failure doesn't stop the others.
- `Tenancy::all()` lists every tenant.

## 0.12.0 - 2026-12-20

### Added

- Token scopes: `Tokens::issue()`, `Jwt::issue()`, and `token:create --scopes` give a token scopes, and `#[Scope('notes:read')]` or the `scope:` middleware requires them. A token without them gets 403 with `WWW-Authenticate: Bearer error="insufficient_scope"`. Tokens issued without scopes have them all, so existing tokens keep working; database tokens store scopes in an optional `scopes` column on `api_tokens`. `Auth::hasScope()` checks in code, `actingAs()` takes scopes, and the OpenAPI document lists each route's scopes.
- Multi-tenancy in one shared database: list the tables whose rows belong to tenants in `config/tenancy.php`, and the `tenant` middleware finds the request's tenant by header, subdomain, path, or token claim. It answers 400 when none is named, 404 when it's unknown, and 403 when the signed-in user isn't a member. The query builder scopes every select, count, update, and delete on those tables to the tenant's `tenant_id` and fills it in on insert, throws when a query would cross tenants or runs with no tenant set, and offers `withoutTenant()` for work across tenants. Queued jobs run for the tenant that queued them, factories fill in the tenant, `onTenant()` names it in tests, and the OpenAPI document lists the tenant header and its errors.

## 0.11.0 - 2026-12-20

### Added

- Relations: `#[BelongsTo]`, `#[HasMany]`, and `#[BelongsToMany]` on an output class's constructor parameters fill them from related rows. A query loads the ones it names, `->with('author', 'comments.user')`, each with one query for all the rows at once, so a list never makes a query per row. Relations not named are left out of the response. The OpenAPI document and TypeScript client type them as optional objects and lists of objects.
- `Connection::fetch()`, `fetchOne()`, and `fetchPage()` take the relations to load, and `Connection::mapRows()` builds objects, with relations, from rows already read.
- Test factories: a `Legaci\Testing\Factory` subclass names a table and each new row's values, and `$this->factory(NoteFactory::class)->create()` inserts a row and returns it as stored. Values a test passes, and states, override the definition, and a closure value, such as one that creates the row's user, runs only when nothing overrides it. `php legaci make:factory Billing/Invoice` creates one in a module's tests.

### Changed

- An action that returns an `int`, `float`, or `bool` answers with JSON, such as `0` or `false`, and the OpenAPI document and TypeScript client type it as a number or boolean. It was sent as text, so `false` was an empty body, the client typed every one as a string, and contract checks rejected a correct integer. A `string` is still sent as `text/plain`.

## 0.10.0 - 2026-12-20

### Added

- Streaming responses: an action that returns a `Generator` streams server-sent events, one per yielded value, named by its key. The request's state, trace span, and metrics last until the last event is sent; an exception mid-stream is sent as an `error` event; and a client that disconnects stops the generator. `#[ListOf]` types each event's data in the OpenAPI document, `TestResponse::events()` reads the events in tests, and contract checks validate them.
- The TypeScript client streams events: a streaming route becomes an async generator of typed `ServerSentEvent`s with their dates revived. Leaving the loop closes the connection, and an `error` event throws `ApiError`.
- CI tests on PHP 8.5 and 8.6.

## 0.9.0 - 2026-12-20

### Added

- A readiness route: `withRouting(ready: '/ready')` checks the database, the cache store, and Redis when the queue uses it, and answers 503 naming the failing check when one fails. Apps add their own checks with `Health::check()`. The existing `health` route stays the liveness check.
- A queued job links to the request that queued it: pushing a job with tracing on opens a `send` producer span, and the job's span links back to it.
- Job and query metrics: `messaging.process.duration` times each job by queue and class, and `db.client.operation.duration` times each query by operation, both with `error.type` on failures. `queue:work` and `schedule:work` export metrics on `OTEL_METRIC_EXPORT_INTERVAL`, as FrankenPHP workers do.

### Changed

- With tracing on, jobs are stored with their trace context. Run workers on 0.9 before web servers that write these jobs, since an older worker can't read them; jobs queued with tracing off are stored as before.

## 0.8.0 - 2026-12-20

### Added

- OpenTelemetry tracing: spans for each request, query, queued job, webhook delivery, and scheduled task, and requests continue the caller's `traceparent`. The framework now requires `open-telemetry/api`; tracing turns on when the app installs `open-telemetry/sdk` and an exporter, and costs nothing measurable when it's off.
- OpenTelemetry metrics: the `http.server.request.duration` histogram counts and times every request by method, status, and route. A FrankenPHP worker exports metrics every `OTEL_METRIC_EXPORT_INTERVAL`, since PHP's SDK otherwise waits for the process to end.

### Changed

- `Http\Kernel`'s constructor and `DeliverWebhook::handle()` take a `Telemetry\Telemetry`, which the container passes in. A subclass of `Kernel` with its own constructor needs to pass it on.

## 0.7.1 - 2026-12-20

### Fixed

- Automatic ETags cost about 1.7 µs per GET instead of 7.5 µs. The kernel no longer has Symfony rebuild `Cache-Control` when it adds the ETag, and checks for a 304 only when the request is conditional.

## 0.7.0 - 2026-12-20

### Added

- Redis as a cache store and queue connection: set `CACHE_STORE=redis` or `QUEUE_CONNECTION=redis`, and `config/redis.php` points at the server. It needs the phpredis extension. Redis queues claim jobs once, delay and retry them, reclaim jobs whose worker died, and send jobs pushed inside a transaction only when it commits. Failed jobs still go to the `failed_jobs` table.
- `Connection::afterCommit()` runs work once the outermost transaction commits, and drops it on a rollback.

### Changed

- `Queue::delete()` and `Queue::release()` take the job array `reserve()` returned instead of its ID.

## 0.6.0 - 2026-12-20

### Added

- Scheduled tasks: invokable `#[Scheduled]` classes, listed in a module's `$schedule`, run when due by `php legaci schedule:run` from cron, or by `schedule:work` where cron isn't available. Each runs once a minute across servers and never overlaps itself. `schedule:list` shows when each runs next.
- The framework schedules an hourly prune of expired database cache entries, such as old rate limit counts and idempotency keys, which stayed in the table before.
- CI runs the tests on PHP 8.2 and 8.4 against SQLite, MariaDB, and Postgres, and PHPStan at level 8, on every push and pull request. `composer analyse` runs PHPStan locally.

### Fixed

- `cursorPage()` with fewer than 1 per page no longer throws a TypeError; it returns one row per page, as it already queried.
- A database config without a `database` key no longer triggers an undefined key warning.

## 0.5.0 - 2026-12-20

### Added

- Cursor pagination: `CursorInput` and `$query->cursorPage()` page through rows by their `orderBy` columns, so a page stays correct while rows are added and stays fast deep into a table. Responses carry `meta.next_cursor`, and the OpenAPI document and TypeScript client type them.
- Every successful `GET` answers with an `ETag`, and a matching `If-None-Match` gets a 304 without the body.
- `Legaci\Http\Preconditions` checks `If-Match` on writes, answering 412 when the resource changed since the client read it, or 428 when `If-Match` is required and missing. The OpenAPI document lists both.
- `#[Idempotent]` makes a write safe to retry: a repeat with the same `Idempotency-Key` header gets the first response back instead of running again. Reusing a key for a different request answers 422, and a retry while the first still runs answers 409.
- Webhooks: `$webhooks->send($url, $secret, new InvoicePaid(...))` delivers a `#[Webhook]` event from the queue, signed as the Standard Webhooks spec says, with retries for about seven and a half hours and a `WebhookFailed` event after the last. `Signature::verify()` checks incoming ones. Receivers on private networks are refused unless `webhooks.allow_private_networks` is on. Modules list their events in `$webhooks`, and the OpenAPI document describes them.
- The TypeScript client takes an operation's header parameters, such as `Idempotency-Key`, as a typed `headers` argument.

## 0.4.0 - 2026-12-20

### Added

- MySQL, MariaDB, and Postgres are tested alongside SQLite: the query builder, pages, transactions, migrations, tokens, the database cache, and the queue all run on each. Set `LEGACI_TEST_MYSQL` and `LEGACI_TEST_PGSQL` to run those tests.
- A migration can have a file per database, such as `create_notes.pgsql.sql` next to `create_notes.sql`, for SQL that differs between them. The starter's migrations have MySQL and Postgres files.
- The README has benchmark results against a tuned Symfony app.

### Fixed

- `Connection::insert()` works on Postgres tables without a sequence, and inside a transaction no longer aborts it there.
- Transactions no longer fail at commit on MySQL after a statement such as `create table` ended them early.
- `Auth::user()` works on MySQL, which rejected its double-quoted table name.
- SQLite pragmas in `config/database.php` no longer break other drivers.
- Requests are about 3 µs faster: the HTTP kernel built the CORS service on every request, even with CORS off.
- The starter's cache table stores expiry times in a `bigint`, so they last past 2038.

## 0.3.1 - 2026-12-19

### Fixed

- `Application::VERSION` reports 0.3.1; 0.3.0 still reported 0.2.0.

## 0.3.0 - 2026-12-19

### Added

- Pagination: return a `Page` and name its item type with `#[ListOf]`, and the OpenAPI document and TypeScript client get a typed page, such as `NotePage`.
- Authorization: abilities checked with `#[Can('notes.delete')]` on an action or `Gate` in code.
- HTTP test helpers in `MakesRequests`: `get()`, `post()`, `actingAs()`, named-route URLs, and assertions on status, JSON, and problems.
- Contract checks: every test response is checked against the OpenAPI document, and routes declare their own error statuses with `errors: [404]`.
- `make:module` and `make:controller` scaffold a first test.
- Errors are RFC 9457 problems, sent as `application/problem+json`, and the `Problem` exception gives a failure its own type and extension members.
- CORS, set in `config/cors.php`, with preflight answers and headers on every response, errors included.
- Logging through a PSR-3 logger, with optional one-line request logs.
- A cache with database and array stores.
- Rate limits with `#[RateLimit]` and the `throttle` middleware, with `RateLimit-*` and `Retry-After` headers.
- File uploads as typed input fields, and storage disks through Flysystem.
- `migrate:rollback`, `-- down` sections in migrations, and module seeders with `db:seed`.
- A small query builder on `Connection`.
- Database-backed queues with retries, backoff, and failed jobs, run by `queue:work`.
- Mail through Symfony Mailer, sent at once or queued.
- API versioning: `app.versions`, routes served in each version, `#[Since]` and `#[Until]`, per-version OpenAPI documents and clients, and `Deprecation` and `Sunset` headers.

### Changed

- Error bodies are problems: `{"message": ...}` became `{"type", "title", "status", "detail"}`, and validation errors sit in `errors` beside them.
- With `app.versions` set, controller routes move under `/v1`, `/v2`, and so on, and their names start with the version, as in `v2.notes.show`.
- `Connection::quote()` is public.
- The framework now requires `league/flysystem`, `psr/log`, `symfony/mailer`, and `symfony/mime`.

## 0.2.0 - 2026-12-17

### Added

- Business domains: `domains/<Domain>/<Module>`, with dependencies between domains declared and checked by `modules:check`, like those between modules.

### Changed

- An action's OpenAPI summary is the first paragraph of its doc comment, not only its first line.

## 0.1.0 - 2026-12-17

The first release.

- An API-only framework on Symfony's HttpFoundation, Routing, Console, and Dotenv, with attribute routes and no facades.
- Typed input classes with validation, custom messages, `#[Trim]`, `#[Required]`, and `#[WrongType]`, and JSON output classes, with snake_case field mapping.
- OpenAPI 3.1 documents and typed TypeScript clients generated from routes and those classes, with ISO dates revived as `Date` objects.
- Modules with checked boundaries, events, and host routing.
- A database layer with SQL migrations, and bearer token and JWT authentication.
- FrankenPHP worker mode: routes compiled once, `legaci optimize`, resettable services, PHP settings restored after each request, a fresh-app-per-request mode, and a leak test helper.
- The `legaci` command-line tool.
