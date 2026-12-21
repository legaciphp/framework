# Legaci

Legaci is an API-first PHP framework built on Symfony components: HttpFoundation for requests and responses, Routing for matching and URL generation, Console for the `legaci` command-line tool, and Dotenv for configuration.

Code is organised by feature, controllers declare their own routes with attributes, and every response and error is JSON by default.

This repository is the framework package, `legaci/framework`. To start a new API, install [the Legaci installer](https://github.com/legaciphp/installer) and run `legaci new my-api`, or `legaci new my-app --nuxt` for a Nuxt frontend beside it. The app comes from the starter at [legaciphp/legaci](https://github.com/legaciphp/legaci).

## Packages

| Package | Repository | Contents |
| --- | --- | --- |
| `legaci/framework` | [legaciphp/framework](https://github.com/legaciphp/framework) | The framework (`Legaci\` namespace) |
| `legaci/legaci` | [legaciphp/legaci](https://github.com/legaciphp/legaci) | The starter app |
| Not on Packagist | [legaciphp/nuxt](https://github.com/legaciphp/nuxt) | A Nuxt 4 frontend starter kit: sign-in and a dashboard on the generated TypeScript client |
| `legaci/eloquent` | [legaciphp/eloquent](https://github.com/legaciphp/eloquent) | Laravel's Eloquent ORM on Legaci's connection, with typed output classes; see [the docs](https://legaci-php.mintlify.app/database/eloquent) |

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

Route parameters and container services are injected by name and type. Actions return arrays or objects (sent as JSON), `null` (204 No Content), a string (plain text), a generator ([server-sent events](#streaming-responses)), or any Symfony `Response`. `abort(404, 'Order not found.')` ends a request with an error.

Every error is an [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem, sent as `application/problem+json`, so clients handle one shape for every failure:

```json
{"type": "about:blank", "title": "Not Found", "status": 404, "detail": "Order not found."}
```

`type` is `about:blank` when the status says it all, and `title` is then the status text. `detail` says what went wrong this time; an unexpected exception's message stays out of it unless `app.debug` is on. For failures a client should tell apart by more than the status, throw a `Legaci\Http\Exceptions\Problem` with your own type URI, title, and extension members, which sit beside the standard ones:

```php
throw new Problem(409, 'https://example.com/problems/seat-taken', 'The seat is taken.',
    detail: 'Seat 14C was booked a moment ago.', extensions: ['seat' => '14C']);
```

To change how errors render, bind a subclass of `Legaci\Core\Exceptions\Handler` in a service provider and override `render()`. A path no route matches throws `Legaci\Http\Exceptions\NoMatchingRouteException` and a body that isn't valid JSON throws `MalformedJsonException`, so your handler can reword them without matching on messages.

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

Each rule takes a `message` that replaces its default error. `#[Trim]` trims a string before its rules run, and a value that is blank once trimmed counts as missing. `#[Required]` makes a field required even when it's nullable or has a default, and sets its missing error. `#[WrongType]` sets the error for a value of the wrong type, such as a number sent for a string:

```php
public function __construct(
    #[Trim]
    #[Required(message: 'Write something first.')]
    #[WrongType(message: 'Send the body as text.')]
    #[Length(max: 500, message: 'Keep it under 500 characters.')]
    public string $body,
) {
}
```

Invalid input ends the request with a 422 response listing every error by field path:

```json
{
    "type": "about:blank",
    "title": "Unprocessable Content",
    "status": 422,
    "detail": "The given data was invalid.",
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
- Routes that take input also document their 400 and 422 error responses, and routes behind `auth` or `#[Can]` their 401 and 403.
- Errors an action answers itself, such as `abort(404)`, are declared on its route: `#[Get('/orders/{id}', errors: [404])]`, or `->errors([404])` on a route defined in code.
- Each operation is tagged with its feature folder (`App\Users\UserController` is `Users`), named by its route name, and summarised by the first line of the method's doc comment.

Serve it from a route, or export it:

```php
->withRouting(controllers: __DIR__.'/../app', openapi: '/openapi.json')
```

```bash
php legaci openapi:export --output=openapi.json
```

Some things can't be described from types alone: arrays without `#[ListOf]`, actions without a return type, and custom rules appear as unconstrained schemas.

### Deprecating a route

Mark a route, or a whole controller, as on its way out:

```php
use Legaci\Routing\Attributes\Deprecated;

#[Get('/notes/search')]
#[Deprecated(since: '2026-12-21', sunset: '2027-06-30', link: 'https://example.com/changes')]
public function search(): array
```

Its responses carry `Deprecation` (RFC 9745) and `Sunset` (RFC 8594) headers, and a `Link` with `rel="deprecation"` when you give one. Its operation is marked deprecated in the OpenAPI document, with the dates in its description and the sunset in `x-sunset`, and its TypeScript client method is marked `@deprecated`, so editors strike it through. A deprecated route in a deprecated API version takes the earlier of each date. `->deprecated('2026-12-21')` does the same for a route defined in code. Import the attribute: PHP's own `#[\Deprecated]` only warns PHP callers, so Legaci refuses it, or any other `Deprecated`, on a route.

### Catching breaking changes

`openapi:diff` compares the app's contract with the one clients were built from, and fails when a change can break them:

```bash
php legaci openapi:export --output=openapi.json   # at each release, and commit it
php legaci openapi:diff openapi.json              # in CI
```

It reads each change in the direction clients see it. A request may accept more than before, but not less: a new required field or parameter, a removed enum value, a tighter limit, a removed sort key, or newly required authentication or scopes breaks clients. A response may promise less than before, but not more: a removed field, a field that may now be null or missing, a new enum value, or a changed type breaks clients that read it. Removing a route breaks clients too, unless it was deprecated with a sunset that has passed. Additions, and fields a request no longer reads, pass and are listed. `--against=other.json` compares two files, and `--api-version=v1` one version's document.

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

Each schema becomes an interface or type, and each route a method named after its route name (`orders.store` is `ordersStore`). Path parameters come first, then the request body, then query parameters. Other error statuses throw `ApiError`, whose `message` is the problem's detail or title, with `status`, the problem's `type`, and the parsed `body` with any extension members. The OpenAPI document describes errors with the `Problem` and `ValidationProblem` schemas.

Date-time fields in responses arrive as `Date` objects, including inside nested objects and lists. Date fields in input accept a `Date`, sent as an ISO 8601 string in UTC, or a string. For a date-only field, such as a delivery day, send a string like `'2026-12-24'`: a `Date` made at local midnight can fall on the previous day in UTC.

A [streaming route](#streaming-responses) becomes an async generator of typed events, read as they arrive. Breaking out of the loop closes the connection, which stops the action's generator on the server, and an `error` event throws `ApiError`:

```ts
for await (const { event, data } of api.importsProgress(3)) {
    if (event === 'done') break;
    console.log(data.rows_done);
}
```

For a whole frontend built on it, start from the [Nuxt starter kit](https://github.com/legaciphp/nuxt), which keeps the token in an httpOnly cookie on its server.

## API versions

Change an API without breaking the clients already using it. List the versions, oldest first, in `config/app.php`:

```php
'versions' => [
    'v1' => ['deprecated' => '2026-12-01', 'sunset' => '2027-06-30'],
    'v2' => [],
],
```

Every controller route is then served in every version, under its prefix, as in `/v1/notes` and `/v2/notes`. In an app with a `prefix`, the version comes after it, as in `/api/v2/billing/invoices`. Only the actions that change need a new version:

```php
#[Get('/notes/{id}', name: 'notes.show'), Until('v1')]
public function showV1(int $id): NoteV1 { /* ... */ }

#[Get('/notes/{id}', name: 'notes.show'), Since('v2')]
public function show(int $id): Note { /* ... */ }
```

`#[Since]` and `#[Until]` go on an action or a whole controller, and name the first and last version a route is in. For a small difference, type-hint `Legaci\Routing\ApiVersion` and check `$version->atLeast('v2')` instead. A versioned route's name starts with its version, as in `v1.notes.show`, and `url('notes.show')` means the latest version's. Routes defined in code, such as the health check, aren't versioned, and every version of a route shares its rate limit.

Each version has its own OpenAPI document and TypeScript client, with the same method names, so moving a client to v2 shows every change as a type error. `/openapi.json` serves the latest, and `/openapi.json?version=v1` an older one; `php legaci openapi:export --api-version=v1` and `sdk:typescript --api-version=v1` export them. Contract checks in tests use the document of the version a request called.

A version with a `deprecated` date answers with a `Deprecation` header (RFC 9745), and one with a `sunset` date with a `Sunset` header (RFC 8594), on every response, errors included. Its operations are marked deprecated in its document, and its client's methods are marked `@deprecated`, so editors strike them through.

## Streaming responses

An action that returns a `Generator` streams [server-sent events](https://html.spec.whatwg.org/multipage/server-sent-events.html): each value it yields goes out as one event's JSON data as soon as it's yielded, and a string key names the event. `#[ListOf]` types each event's data for the OpenAPI document:

```php
#[Get('/imports/{id}/progress')]
#[ListOf(ImportProgress::class)]
public function progress(int $id, Imports $imports): Generator
{
    foreach ($imports->run($id) as $done) {
        yield 'progress' => new ImportProgress($done);
    }

    yield 'done' => new ImportProgress($imports->total($id));
}
```

```text
event: progress
data: {"rows_done":250}

event: done
data: {"rows_done":1000}
```

The generator runs while the response is sent, with the request's user, services, and trace span still in place; the request ends, for logs, traces, and metrics, after its last event. The status and headers are sent before it starts, so an exception it throws is sent as an `error` event holding the problem the response would have been, and logged. When the client disconnects, the generator stops at its next `yield` and its `finally` blocks run.

In tests, `$this->get('/imports/3/progress')->events()` returns each event's name and decoded data, and contract checks validate each event's data against `#[ListOf]`'s type and fail on an `error` event.

A stream holds a worker for as long as it runs. Under FrankenPHP's worker mode, give long streams their own workers, or keep them short and let clients reconnect.

## Middleware

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->append(TrimStrings::class);
    $middleware->alias(['role' => EnsureRole::class]);
})
```

Middleware implements `handle(Request $request, Closure $next, string ...$parameters)`; `'role:admin,editor'` passes `admin` and `editor`.

### CORS

To let browsers on other origins call the API, list the origins in `config/cors.php`, or in `CORS_ORIGINS` in the starter's `.env`:

```php
'origins' => ['https://app.example.com', 'https://*.example.com'],
```

The kernel then answers preflight `OPTIONS` requests itself and adds the CORS headers to every response, errors included, so a browser can read a 401 or a 422 as well as a 200. `*` in an origin matches subdomains, and `'*'` alone allows any origin. The file also sets the allowed methods and request headers, the response headers browsers may read (`exposed_headers`), `credentials` for cookies, and `max_age` for caching preflights. With credentials on, the request's origin is echoed in place of `*`, as browsers require. With no origins, CORS is off, and a frontend behind a proxy, as in the Nuxt kit, doesn't need it.

## Services

The container builds any class and its dependencies without registration. Bind interfaces and shared services in a service provider's `register()` method with `bind()` (a new instance each time), `singleton()` (one for the app's lifetime), or `scoped()` (one per request), and list providers in `bootstrap/providers.php`. There are no facades: inject what a class needs.

## Domains and modules

A Legaci app is a set of business domains, and each domain is a set of modules. Each module owns its routes, input and output classes, services, migrations, and tests, and other modules may use only what it publishes. A domain groups related modules, such as Billing and Orders in Commerce, and decides which other domains its modules may depend on. It's still one app and one deploy, but `php legaci modules:check` enforces the boundaries at both levels.

```text
my-api/
├── app/                     app-wide wiring only, such as the exception handler
├── kernel/                  shared foundations any module may use (namespace Kernel\)
├── domains/
│   ├── Identity/
│   │   └── Accounts/
│   └── Content/
│       ├── ContentDomain.php    optional: prefix, host, middleware, dependsOn
│       └── Publishing/
│           ├── src/                 namespace Publishing\
│           │   ├── PublishingModule.php
│           │   ├── Contracts/           what other modules may call
│           │   ├── Events/              what other modules may listen to
│           │   └── Posts/               a feature: controller, input, output, service
│           ├── database/migrations/
│           └── tests/
└── bootstrap/app.php        ->withModules()
```

A domain may declare itself in `domains/<Name>/<Name>Domain.php`, in namespace `Domains\<Name>`. Its prefix, host, and middleware apply to every module in it, in front of each module's own:

```php
namespace Domains\Content;

final class ContentDomain extends Domain
{
    protected string $prefix = '/content';          // /content/publishing/posts
    protected ?string $host = null;                 // or serve the whole domain on 'cms.example.com'
    protected array $dependsOn = [IdentityDomain::class];
}
```

A domain without a class has no prefix and depends on no other domain. Module names are namespaces, so each must be unique across domains.

A module declares itself in one class:

```php
namespace Publishing;

final class PublishingModule extends Module
{
    protected string $prefix = '/publishing';      // URI prefix for its routes
    protected ?string $host = null;                // or serve it only on 'admin.example.com'
    protected array $dependsOn = [AccountsModule::class];
    protected array $listen = [UserDeleted::class => [RemoveTheirPosts::class]];

    public function register(): void
    {
        $this->app->singleton(Posts\Posts::class);
    }
}
```

`->withModules()` in `bootstrap/app.php` finds every `domains/<Domain>/<Name>/src/<Name>Module.php`. Legaci then discovers each module's controllers under its domain's and its own prefix and host, runs its migrations with everyone else's in file name order, picks up its commands from `src/Console/Commands`, and tags its operations in the OpenAPI document with the module's name.

`modules:check` reads the source without running it, and fails when:

- a module uses another module's classes outside `Contracts\` and `Events\`
- a module uses another's `Contracts\` without listing it in `$dependsOn`
- a module depends on a module in another domain that its domain doesn't list in `$dependsOn`
- `kernel/` uses any module
- modules or domains depend on each other in a cycle

Events let a module react to another without depending on it, across domains too. Dispatch any object through `Psr\EventDispatcher\EventDispatcherInterface`, and list invokable listener classes in `$listen`. Listeners run in the same request and are built fresh each time, so they're safe in a worker.

`php legaci make:module Commerce/Billing` creates the Billing module in the Commerce domain, with a first test in `tests/BillingTest.php` on your `Tests\TestCase` (or on `MakesRequests` when the app has none), and adds its namespaces to `composer.json`. `make:controller Billing/Invoices/InvoiceController` adds a controller with a named route and a test for it in `tests/Invoices/InvoiceControllerTest.php`, `make:migration create_invoices --module=Billing` adds a migration, and `migrate --module=Billing` runs only its migrations.

## Database

Legaci speaks SQL. `Legaci\Database\Connection` wraps PDO, opens on first use, and reads rows straight into your own classes through their constructors, so the class you read from the database can be the class you return as JSON:

```php
final class Note
{
    public function __construct(
        public int $id,
        public string $title,
        public bool $isPinned,          // from column is_pinned, stored as 0 or 1
        public DateTimeImmutable $createdAt,
        public array $tags = [],        // from a JSON column
    ) {
    }
}

#[Get('/notes')]
public function index(Connection $db, Auth $auth): array
{
    return $db->fetch(Note::class, 'select * from notes where user_id = :user order by id desc', ['user' => $auth->id()]);
}
```

A parameter reads the column with its own name or its snake_case name, converted to its type: integers, floats, booleans, strings, dates, backed enums, and arrays stored as JSON. `select()` and `selectOne()` return arrays, `scalar()` returns one value, `execute()` returns the number of changed rows, and `insert($table, $values)` returns the new ID. `transaction(fn ($db) => ...)` commits when the closure returns and rolls back when it throws; a transaction inside another joins it.

For the everyday filtering, sorting, and writing, `$db->table()` builds the SQL:

```php
$notes = $db->table('notes')
    ->where('user_id', $auth->id())
    ->where('archived_at', null)              // is null
    ->where('status', ['draft', 'review'])    // in (...)
    ->orderBy($filters->sort, 'desc')
    ->page($page->page, $page->perPage, Note::class);

$db->table('notes')->where('id', $id)->update(['title' => $input->title]);
```

`where()` takes a value, or an operator such as `>`, `like`, or `!=` and a value, and conditions join with `and`; `whereRaw('lower(email) = ?', [$email])` adds one in SQL. A query reads with `get()`, `first()`, `fetch(Note::class)`, `fetchOne()`, `page()`, `value('title')`, `count()`, or `exists()`, takes `select()`, `limit()`, and `offset()`, and writes with `insert()`, `update()`, and `delete()`. Values are always bound, and column names must be plain names, such as `title` or `notes.title`, so a sort column from a request can't inject SQL. Joins, grouping, and the rest stay plain SQL.

`config/database.php` picks the driver: `sqlite` (the default, at `storage/database.sqlite` in WAL mode), `mysql` (MySQL or MariaDB), or `pgsql`. The test suite runs the query builder, pages, transactions, migrations, tokens, the cache, and the queue on all three. In a worker, the connection stays open across requests, and a transaction a request leaves open is rolled back before the next one.

### Filtering and sorting lists

Declare what a list can be filtered and sorted by in an input class, and `filter()` applies what the client sent:

```php
final class NoteQuery implements Input
{
    public function __construct(
        #[Filter, ListOf(Status::class)] public array $status = [],    // ?status[]=draft&status[]=review
        #[Filter(op: 'contains')] public ?string $title = null,       // any case
        #[Filter('created_at', op: '>=')] public ?DateTimeImmutable $since = null,
        #[Sort(['title', 'date' => 'created_at'])] public string $sort = '-date',
    ) {}
}

#[Get('/notes')]
#[ListOf(Note::class)]
public function index(NoteQuery $query, CursorInput $page, Connection $db): CursorPage
{
    return $db->table('notes')->filter($query)->cursorPage($page->cursor, $page->perPage, Note::class);
}
```

A `#[Filter]` field filters its snake_case column, or the column it names, only when the client sends it. `op` is `=`, `!=`, `<`, `<=`, `>`, `>=`, `contains`, or `starts_with`; the last two ignore case and treat `%` and `_` as text. A list matches any of its values, or none with `!=`. Values are validated by their types like any input, so `?status[]=open` gets a 422 naming the allowed values.

`#[Sort]` names the keys a client may sort by, each its own column or mapped to one. The client sends keys separated by commas, with `-` for descending, such as `?sort=-date,title`; anything else is a 422. Every order ends with `id` in the last key's direction, so rows that tie keep one order and cursor pages never skip or repeat; pass `unique:` to name another unique column. Nothing the client sends reaches the SQL except as a bound value.

The OpenAPI document describes each filter and gives the sort parameter a pattern of its keys, and the TypeScript client types it as `Sort<"title" | "date">`, so `client.notesIndex({ sort: '-date' })` compiles and `sort: 'id'` doesn't.

If you'd rather use Eloquent models, [`legaci/eloquent`](https://github.com/legaciphp/eloquent) runs them on this same connection, with typed output classes for the API contract. See [Eloquent](https://legaci-php.mintlify.app/database/eloquent) in the docs.

### Relations

An output class takes related rows through its constructor too. An attribute says where they come from, and `with()` says which to load:

```php
final class Note
{
    public function __construct(
        public int $id,
        public string $title,
        #[BelongsTo('users', foreignKey: 'user_id')]
        public User $author,
        #[HasMany(Comment::class, 'comments', foreignKey: 'note_id', orderBy: 'created_at desc')]
        public array $comments,
        #[BelongsToMany(Tag::class, 'tags', pivot: 'note_tag', foreignPivotKey: 'note_id', relatedPivotKey: 'tag_id')]
        public array $tags,
    ) {
    }
}
```

```php
$notes = $db->table('notes')->with('author', 'comments.user')->orderBy('id', 'desc')->page($page->page, $page->perPage, Note::class);
```

`fetch()`, `fetchOne()`, `page()`, and `cursorPage()` load each named relation with one query for all the rows at once, so 50 notes with their authors and comments take three queries, not 101. A dot reaches a relation's own relations: `comments.user` loads each comment's user too. Relations the query doesn't name are left unset, so the response leaves them out, and nothing loads behind your back later. Naming a relation the class doesn't have throws. The OpenAPI document and TypeScript client mark relations optional, such as `author?: User`, since each endpoint chooses which to send.

To leave a relation unset, Legaci builds the object without running its constructor, so a class with relations must declare every constructor parameter as a property, as in the example; one that doesn't is refused when a relation is left out. Readonly classes work.

`#[BelongsTo]` reads the foreign key from the row, which defaults to the parameter's name with `_id`, so `public User $user` reads `user_id`; make the parameter nullable when the key can be null. `#[HasMany]` and `#[BelongsToMany]` fill an `array`, ordered by `id` unless `orderBy` says otherwise, and type it in the OpenAPI document and the TypeScript client as a list of their class. `$db->fetch(Note::class, $sql, $bindings, with: ['author'])` and `$db->mapRows(Note::class, $rows, ['author'])` take the same names, for SQL you write and rows you've already read.

### Pagination

Return a `Legaci\Pagination\Page` and name its item type with `#[ListOf]`. The OpenAPI document and the TypeScript client then get a precise type for each kind of page, such as `NotePage` with `data: Note[]`:

```php
#[Get('/notes')]
#[ListOf(Note::class)]
public function index(NoteFilters $filters, PageInput $page, Connection $db): Page
{
    return $db->fetchPage(Note::class, 'select * from notes where user_id = ? order by id desc', [$filters->userId], $page->page, $page->perPage);
}
```

`PageInput` reads `?page=2&per_page=25`, 15 per page by default and at most 100, next to the action's own filters. `fetchPage()` and `selectPage()` count the rows the query matches and fetch only the requested page; give the query an `order by` so pages don't overlap. The response holds `data` and `meta` with the current page, last page, items per page, total, and the positions of the first and last items. `Page::of($items, $total, $page, $perPage)` builds a page from anything, and `$page->map(fn ($row) => ...)` turns its items into others. `#[ListOf]` also types an action that returns a plain array.

#### Cursor pagination

Page numbers get slower the deeper a client reads, since the database counts every row and skips the earlier pages, and rows added meanwhile shift items onto the next page twice. For long or changing lists, such as feeds and event logs, return a `CursorPage` instead. Each response carries a cursor for the rows after it:

```php
#[Get('/events')]
#[ListOf(Event::class)]
public function index(CursorInput $page, Connection $db): CursorPage
{
    return $db->table('events')
        ->where('account_id', $this->auth->id())
        ->orderBy('created_at', 'desc')
        ->orderBy('id', 'desc')
        ->cursorPage($page->cursor, $page->perPage, Event::class);
}
```

```json
{"data": [{"id": 98, "...": "..."}], "meta": {"per_page": 15, "next_cursor": "WyIyMDI2LTEyLTIwIDA5OjMwOjAwIiw5OF0"}}
```

`CursorInput` reads `?cursor=...&per_page=25`; leave out the cursor for the first slice, then send each response's `next_cursor`, which is null on the last one. `cursorPage()` reads only the rows it returns, plus one to learn whether more follow, whatever the depth. End the order with a column no two rows share, such as `id`, and order only by columns that are never null. A cursor holds the last row's values of the order columns, encoded but not encrypted. Those values are only bound into the comparison and the query's own `where()` conditions still apply, so an edited cursor can only move where the slice starts; a malformed one fails validation with a 422. The OpenAPI document and the TypeScript client name each kind, such as `EventCursorPage`. Cursors only go forward.

### Migrations and seeders

Migrations are plain SQL files in `database/migrations` and each module's `database/migrations`, run together in file name order. `php legaci make:migration create_notes --module=Notes` creates one, and `php legaci migrate` runs the ones that haven't run yet, creating the SQLite file if it's missing. A `-- down` line splits a file into the SQL that migrates and the SQL that undoes it:

```sql
create table notes (id integer primary key, title text not null);

-- down
drop table notes;
```

`php legaci migrate:rollback` undoes the last `migrate` run, newest file first, and `--step=3` undoes the last three. It checks every file first and changes nothing if one has no `-- down` section. Each file runs in a transaction, but MySQL commits table changes as it goes, so keep one change per file there.

When SQL differs between databases, such as `autoincrement` against `auto_increment` or `generated always as identity`, add a file per driver next to the shared name: `create_notes.pgsql.sql`, `create_notes.mysql.sql`, and `create_notes.sqlite.sql`. On each database, the file for its driver replaces `create_notes.sql`, and the migration is recorded once under the shared name. `migrate` stops before running anything if a migration has files only for other databases. The starter's migrations have MySQL and Postgres files next to their SQLite ones.

Seeders fill a development database. A module lists them, and `php legaci db:seed` runs each one's `run()`, with its dependencies injected, in a transaction:

```php
final class NotesModule extends Module
{
    protected array $dependsOn = [AccountsModule::class];

    protected array $seeders = [Seeders\SampleNotes::class];
}
```

A module's seeders run after those of the modules it depends on, so they can use the rows those made. `--module=Notes` runs one module's seeders.

## Authentication

Put `middleware: 'auth'` on a route to require an `Authorization: Bearer` token; requests without a valid one get 401. Type-hint `Legaci\Auth\Auth` to see who called:

```php
#[Get('/me', middleware: 'auth')]
public function me(Auth $auth): User
{
    return $auth->user();   // the users row, as config('auth.user')
}
```

`Auth` is scoped, so a worker builds a new one for each request and never hands one caller's identity to the next. `id()` and `check()` work without a user class.

`Legaci\Auth\Tokens` issues tokens with `issue($userId, $name)`, checks them, and revokes them with `revoke($token)`. A token, such as `lgc_3f9a…`, is shown once; the `api_tokens` table stores only its SHA-256 hash. `php legaci token:create 1 --name=laptop` issues one from the command line. The starter app's first migration creates the `users` and `api_tokens` tables.

### JSON Web Tokens

Set `'tokens' => 'jwt'` in `config/auth.php` and `JWT_SECRET` in `.env`, and the same `auth` middleware accepts JWTs signed with HS256, HS384, or HS512. A token passes when its header names exactly the configured algorithm, its signature matches, its integer `exp` hasn't passed, any `nbf` has, and it has a `sub`. Every signature is checked on every request. `$auth->id()` is the `sub`, and `$auth->claim('username')` reads any other claim. `Legaci\Auth\Jwt::issue($userId, ['role' => 'admin'])` signs a token, and so does `php legaci token:create 1` in JWT mode.

To accept another kind of token, or to add your own claim rules on top of `Jwt`, implement `Legaci\Auth\TokenVerifier` and set `'tokens'` to its class.

A failed check throws `Legaci\Auth\AuthenticationException`, rendered as 401. Its `reason` is `missing` (no bearer token), `invalid` (malformed, forged, expired, or unknown), or `claims` (genuine, but with unacceptable claims), so a custom exception handler can word each one.

The OpenAPI document marks routes behind `auth` with bearer security and a 401 response. Pass the token to the TypeScript client with `new Client({ baseUrl, headers: { Authorization: 'Bearer ' + token } })`.

## Authorization

Authentication says who is calling; abilities say what they may do. An ability is a named check that returns `true` to allow. Modules declare theirs next to their event listeners, and routes require them with `#[Can]`:

```php
final class AccountsModule extends Module
{
    protected array $abilities = [
        'users.delete' => [UserAbilities::class, 'delete'],
    ];
}

final class UserAbilities
{
    public function delete(User $user, int $id): bool
    {
        return $user->owner && $user->id !== $id;
    }
}

#[Delete('/users/{id}', middleware: 'auth')]
#[Can('users.delete')]
public function destroy(int $id): void
```

A check receives the signed-in user, matched by type, and the route's parameters by name, and anything else it type-hints from the container, such as `Auth` to read a JWT's claims. A check can also be an invokable class or, through `Gate::define()`, a closure. Ability names are shared across modules, so each must be unique.

A user without the ability gets 403, and a guest gets 401. Repeat `#[Can]` to require several abilities, or put `can:users.delete` in a module's or domain's middleware to guard all its routes. To decide in code, type-hint `Legaci\Auth\Gate` and call `allows('users.delete', ['id' => $id])` or `authorize(...)`, which throws the same errors. The OpenAPI document lists each route's abilities in its 403 response.

The Gate keeps only the checks and reads the user from each request's `Auth`, so a worker never mixes up callers.

### Token scopes

Abilities limit what a user may do; scopes limit what one token may do, such as a read-only key for a reporting script. Issue a token with scopes, and require them with `#[Scope]`:

```php
$tokens->issue($userId, 'reports', ['notes:read']);
$jwt->issue($userId, scopes: ['notes:read']);  // "scope" claim
php legaci token:create 1 --scopes="notes:read notes:write"

#[Get('/notes', middleware: 'auth')]
#[Scope('notes:read')]
public function index(): array
```

A token without every scope a route lists gets 403 with `WWW-Authenticate: Bearer error="insufficient_scope"`. Scopes match exactly; a token issued without scopes has them all, as does a JWT with no `scope` claim. Repeat `#[Scope]`, or put `scope:notes:read,notes:write` in a module's middleware, to require more. `$auth->hasScope('notes:write')` decides in code, and tests pass scopes with `actingAs($id, scopes: ['notes:read'])`. To store scopes on database tokens, add a column with `alter table api_tokens add column scopes text`; tokens without scopes need no column. The OpenAPI document lists each route's scopes on its bearer security.

## Multi-tenancy

One app can serve many tenants, such as the companies that sign up to it, from one database: each tenant's rows carry its `tenant_id`, and Legaci keeps every query to the current tenant's rows. Name the tables that belong to tenants in `config/tenancy.php`:

```php
return [
    'identify' => 'header',          // or subdomain, path, claim
    'tables' => ['projects', 'invoices'],
];
```

Put `middleware: 'tenant'` on routes, or on a domain, and each request names its tenant by its `slug` in the tenants table:

| `identify` | The tenant comes from |
| --- | --- |
| `header` | the `X-Tenant` header (`header` renames it) |
| `subdomain` | `acme.example.com`, with `'domain' => 'example.com'` |
| `path` | the route's `{tenant}` parameter |
| `claim` | the signed-in token's `tenant` claim |

A request that names no tenant gets 400, and an unknown one 404. A signed-in user must be a member, or gets 403, whichever of `auth` and `tenant` runs first. Members are users whose `tenant_id` matches; set `members` to `['table' => 'memberships', 'user' => 'user_id']` when users join several tenants. With `claim`, the signed token is the proof.

Behind the middleware, type-hint `Legaci\Tenancy\Tenant` for the tenant. The query builder adds `tenant_id = ?` to every select, count, update, and delete on a tenant's table, and fills it in on insert:

```php
$db->table('projects')->where('id', $id)->first();  // only this tenant's
$db->table('projects')->insert(['name' => 'Launch']);
```

Writing another tenant's ID throws, and so does querying a tenant's table with no tenant set, instead of reading everyone's rows. For admin work across tenants, call `->withoutTenant()`. Raw SQL through `select()` is not scoped. Elsewhere, such as in a command, `$tenancy->run($tenancy->find('acme'), fn () => ...)` acts for a tenant. A job queued during a request runs for the same tenant, and fails if the tenant has gone. A worker forgets the tenant after each request.

The tenants table needs `id` and `slug`, and each tenant's table a `tenant_id` column, indexed, since every query filters on it:

```sql
create table tenants (id integer primary key, slug text not null unique);
create table projects (
    id integer primary key,
    tenant_id integer not null references tenants (id),
    name text not null
);
create index projects_tenant_id on projects (tenant_id);
```

### Cache, files, rate limits, and scheduled tasks

While a tenant is set, the rest of the app belongs to it too:

- The [cache](#cache) keeps each tenant's keys apart, so Acme's `dashboard` and Globex's `dashboard` are different entries, and so are idempotency keys. `$cache->shared()` is the cache every tenant sees, for values such as exchange rates.
- A [disk](#file-uploads-and-storage) keeps each tenant's files under `tenants/{id}/`. Paths stay relative to the tenant, so `putFile('avatars', $file)` returns `avatars/3f9c….png` to store as it is. A path with `..` throws, since it could reach another tenant's directory. `$disk->shared()` is the disk without tenants' directories.
- [Rate limits](#rate-limits) count each tenant's callers separately. `#[RateLimit(6000, per: 'hour', by: 'tenant')]` counts all of a tenant's requests together, to stop one tenant using more than its share.
- A [scheduled task](#scheduled-tasks) with `eachTenant: true` runs once for every tenant, acting for it.

With no tenant set, as in a shared route or a command, they're the shared cache, disk, and counts.

In tests, `$this->onTenant('acme')->get('/projects')` names the tenant the configured way, and factories fill in the current tenant. The OpenAPI document lists the tenant header and the 400, 403, and 404 responses.

## Testing your API

`Legaci\Testing\MakesRequests` sends JSON requests through the app in PHPUnit and returns responses you can assert on:

```php
use Legaci\Testing\MakesRequests;

class UserTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        return require __DIR__.'/../../bootstrap/app.php';
    }

    public function test_owners_can_delete_other_users(): void
    {
        $this->actingAs(1)->delete('/users/2')->assertNoContent();
        $this->actingAs(2)->delete('/users/1')->assertForbidden();

        $this->actingAs(1)->get('/users', ['page' => 2])
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(15, 'data');

        $this->actingAs(1)->post('/users', ['email' => 'nope'])
            ->assertInvalid(['email' => 'Must be a valid email address.', 'name']);
    }
}
```

`get($uri, $query)`, `post()`, `put()`, `patch()`, and `delete()` send requests, and `$this->app()` is the app they go to, for running migrations or inserting rows first. `actingAs($userId)` signs in with a real database token or JWT, so requests go through the same `auth` middleware as in production; with JWTs, `actingAs($id, ['role' => 'admin'])` adds claims. `withToken()` and `withHeaders()` set headers for the rest of the test, and `$this->url('invoices.show', ['id' => 7])` finds a named route's URL with its domain's and module's prefixes and host, so tests keep working when those change.

Responses have `assertOk()`, `assertCreated()`, `assertNoContent()`, `assertUnauthorized()`, `assertForbidden()`, `assertNotFound()`, `assertStatus()`, `assertInvalid()`, `assertJson($subset)`, `assertJsonPath()`, `assertJsonCount()`, and `assertHeader()`, and `json('data.0.name')` reads the body. A failed assertion prints the request and the response body, so a surprise 422 or 500 shows why. Every request goes to the same app, which forgets each request's state afterwards, as a worker does.

### Factories

A factory inserts rows with values that satisfy the table, so each test sets only what it's about:

```php
final class NoteFactory extends Factory
{
    protected string $table = 'notes';

    protected function definition(int $n): array
    {
        return [
            'title' => "Note $n",
            'user_id' => fn () => $this->factory(UserFactory::class)->create()['id'],
        ];
    }

    public function pinned(): static
    {
        return $this->state(['pinned' => true]);
    }
}

$note = $this->factory(NoteFactory::class)->pinned()->create(['title' => 'Ship it']);
$this->get("/notes/{$note['id']}")->assertJsonPath('title', 'Ship it');
```

`create()` returns the row as the database stored it, with its ID and column defaults, and `createMany(3)` makes several. `make()` returns the values without inserting them, such as for a request body. The test's values win over states, and states over the definition. A closure value runs only when nothing overrides it, with the row's values so far, so a note creates its own user unless the test passes a `user_id`. `$n` numbers each factory's rows across the test run, which keeps values such as emails unique. `php legaci make:factory Notes/Note` creates `NoteFactory` in the Notes module's `tests/Factories`, for the `notes` table.

### Contract checks

Every response a test receives is checked against the app's own OpenAPI document, which the TypeScript client is generated from. The status must be one the matched operation documents, and the body must fit that status's schema: types, required fields, enums, date formats, and nested objects and lists. Objects may hold only the fields their schema lists, so a column you meant to keep private fails the test instead of reaching clients:

```text
The response breaks the OpenAPI contract:
- body.data.0: missing the required field "active".
- body.data.0.id: expected integer, got string.
- body.data.0: "password_hash" isn't in the schema.
```

Because the document is built from your types, most responses match by construction. The check catches what slips past them: raw database rows returned where `#[ListOf]` promises a class, and error statuses the document doesn't list, such as an `abort(404)` without `errors: [404]` on its route. Actions without a return type, or that return a `Response`, document no exact shape, so any body passes, and requests that match no route aren't checked.

`$this->withoutContractChecks()` turns the checks off for the rest of a test. `assertMatchesOpenApi()` checks one response explicitly, which also works then.

## Rate limits

Limit how often each caller may use a route:

```php
#[Post('/auth/login')]
#[RateLimit(10, per: 'minute')]
public function login(LoginInput $input): Session
```

A caller is the signed-in user, or else the client's IP address, so put a route behind `auth` to count users. `per` takes `second`, `minute`, `hour`, `day`, or a number of seconds, and routes that name the same `bucket` share one count. In a module's or domain's middleware, `throttle:600,60` allows 600 requests per 60 seconds per caller. With [multi-tenancy](#multi-tenancy), each tenant counts its callers separately, and `by: 'tenant'`, or `throttle:6000,60,api,tenant` for bucket `api`, counts a whole tenant's requests together.

Counts live in the cache, so with the database store every worker and server shares them. Windows line up with the clock. Every response carries `RateLimit-Limit`, `RateLimit-Remaining`, and `RateLimit-Reset`, the seconds until the window ends. A caller past the limit gets a 429 problem with `Retry-After`, and the OpenAPI document lists the 429. Behind a load balancer, tell Symfony which proxies to trust with `Request::setTrustedProxies()`, or every caller counts as the balancer's address.

## Conditional requests

Every successful `GET` answers with a strong `ETag` hashed from its body. A client that sends it back in `If-None-Match` gets a `304 Not Modified` with no body when nothing changed, so polling a resource costs a header instead of a download. Browsers do this on their own; other clients keep the ETag next to their copy. An action that sets its own `ETag` keeps it.

To stop two clients overwriting each other's changes, have a write check `If-Match` against the resource as it is now:

```php
#[Put('/notes/{id}', name: 'notes.update')]
public function update(int $id, UpdateNoteInput $input, Preconditions $preconditions): Note
{
    $note = $this->notes->find($id);
    $preconditions->check($note);   // 412 when the note changed since the client read it

    // ...
}
```

Pass `check()` the same object the `GET` route returns, so its ETag matches the one the client has. A stale ETag answers 412, and `If-Match: *` or a list containing the current ETag goes ahead. A request without `If-Match` goes ahead too, unless you call `check($note, required: true)`, which answers 428. The OpenAPI document lists the 412 and 428 for actions that take `Preconditions`. Browsers on another origin can read the ETag only once `ETag` is in `exposed_headers` in `config/cors.php`.

## Idempotency keys

A client that loses its connection during a `POST` can't tell whether the write happened. Mark the action `#[Idempotent]`, and the client can retry safely by sending the same `Idempotency-Key` header, such as a UUID it made for this write:

```php
#[Post('/payments', name: 'payments.store', status: 201)]
#[Idempotent]
public function store(PaymentInput $input): Payment
```

The first request with a key runs, and its response is kept in the cache for 24 hours (`#[Idempotent(hours: 48)]` to change it). A retry with the same key gets that response back, marked `Idempotent-Replayed: true`, without running the action again. Keys belong to the caller, the signed-in user or else the client's IP address, so two users can't collide. Reusing a key for a different request answers 422, and a retry that arrives while the first request is still running answers 409. Exceptions and 5xx responses aren't kept, so the client can retry those. Requests without a key run as usual, unless you write `#[Idempotent(required: true)]`, which rejects them with a 422. In a module's or domain's middleware, `idempotent:86400` (seconds) does the same as the attribute.

The OpenAPI document lists the header and the 409, and the TypeScript client takes it as a typed `headers` argument: `api.paymentsStore(body, { 'Idempotency-Key': crypto.randomUUID() })`. Keep the cache on the database store in production, so every worker and server sees the same keys.

## Cache

Type-hint `Legaci\Cache\Cache` to keep values between requests:

```php
$rates = $cache->remember('exchange-rates', 3600, fn () => $this->bank->rates());
```

`get()`, `put($key, $value, $seconds)`, `has()`, `forget()`, and `remember()` work with any serializable value; null reads as missing. `increment($key, $seconds)` counts hits in a window that starts with the first hit, atomically across workers, which is what rate limits use. While a [tenant](#multi-tenancy) is set, keys belong to it, and `$cache->shared()` reaches the keys every tenant shares.

`config/cache.php` picks the store. `database` keeps values in a `cache_entries` table, which the starter's migration creates, so every worker and server shares them. `redis` keeps them in [Redis](#redis), which every worker and server shares too, and suits busy apps, since rate limits and idempotency keys hit the cache on every request they cover. `array` keeps them in the PHP process: a worker keeps them across requests, but each worker has its own and PHP-FPM forgets them after every request, so it suits tests. Values are stored serialized, so keep the table, or Redis, out of reach of anyone you wouldn't let run code. A class implementing `Legaci\Cache\Store` can replace any of them.

### Redis

The cache and the queue can use Redis, through the [phpredis](https://github.com/phpredis/phpredis) extension: `pecl install redis`, or your package manager's `php-redis`. FrankenPHP's static builds include it. Point `config/redis.php` at the server:

```php
'url' => env('REDIS_URL', 'redis://127.0.0.1:6379'),   // redis://:password@host:6379/2, or rediss:// for TLS
'prefix' => env('REDIS_PREFIX', 'legaci:'),
```

Then set `CACHE_STORE=redis` or `QUEUE_CONNECTION=redis`, or both. Every key starts with the prefix, so give each app sharing a Redis its own. A worker keeps one connection across requests and jobs, and reconnects when Redis restarts.

## Logging

Type-hint `Psr\Log\LoggerInterface` to log. Legaci's logger appends one entry per line, fills `{placeholders}` from the context, and logs an exception under `exception` with its class, message, location, and trace:

```php
$logger->warning('Payment {id} was declined.', ['id' => $payment->id]);
```

`config/logging.php` sets the `path`, a file or a stream such as `php://stderr` for containers; the `format`, `line` for people or `json` for log collectors; and the lowest `level` kept. Unexpected exceptions are logged at the error level; HTTP errors such as 404s and validation failures are answers, not faults, so they aren't. Set `requests` to log one info entry per request, such as `GET /notes 200 in 3.1 ms`, with its route and user. A log that can't be written goes to PHP's own error log instead of failing the request. Any other PSR-3 logger, such as Monolog, can replace it by binding `LoggerInterface` in a service provider.

## Tracing and metrics

Legaci reports traces and metrics with [OpenTelemetry](https://opentelemetry.io). It depends only on the OpenTelemetry API, so both stay off, and cost a boolean check per request, until the app installs the SDK and an exporter:

```bash
composer require open-telemetry/sdk open-telemetry/exporter-otlp
```

The SDK reads its settings from the environment, such as `OTEL_PHP_AUTOLOAD_ENABLED=true`, `OTEL_SERVICE_NAME=notes`, and `OTEL_EXPORTER_OTLP_ENDPOINT=http://collector:4318`. Legaci then opens these spans:

| Span | Kind | Named like | Carries |
|---|---|---|---|
| Each request | server | `GET /notes/{id}` | the method, path, route and its name, and the status; a 5xx and its exception mark it failed |
| Each query | client | `SELECT` | the SQL with its placeholders, never the bound values |
| Each queued job | consumer | `App\Jobs\SendInvoice` | the queue, the job's ID, and its attempt; a thrown exception marks it failed |
| Each webhook delivery | client | `POST` | the receiver's host, the event, and the status |
| Each scheduled task | internal | `App\Tasks\NightlyReport` | its cron expression |

A request continues the trace its caller sent in a `traceparent` header. Queries and deliveries nest under the request, job, or task that ran them. Webhook receivers get no `traceparent`, since they belong to other parties. In a worker no span outlives its request or job.

Queueing a job opens a `send default` producer span, and the job carries its trace context. The job runs in its own trace, with a link back to that span, as OpenTelemetry's messaging conventions recommend, so a job retried hours later doesn't stretch the request's trace across those hours. Each scheduled task starts its own trace.

For metrics, Legaci records three of OpenTelemetry's standard histograms, in seconds. Each also counts what it records, so it gives rates as well as latency:

| Metric | Recorded with |
|---|---|
| `http.server.request.duration` | The method, scheme, status, and route, such as `/notes/{id}`; a 5xx adds `error.type` |
| `messaging.process.duration` | The queue and the job's class; a job that throws adds `error.type`, its exception's class |
| `db.client.operation.duration` | The database system and name, and the operation, such as `SELECT`; a failed query adds `error.type` |

None of them carry anything that grows without bound, such as a path that matches no route or a query's SQL, so they can't flood your metrics backend with series. PHP's SDK exports metrics only when the process ends, so FrankenPHP workers, `queue:work`, and `schedule:work` export them themselves every `OTEL_METRIC_EXPORT_INTERVAL` milliseconds (60 seconds by default), between requests and jobs.

## File uploads and storage

Declare a file like any other input field, and check what it holds:

```php
final class AvatarInput implements Input
{
    public function __construct(
        #[FileType(['image/png', 'image/jpeg']), MaxFileSize(2048)] public UploadedFile $avatar,
        #[ListOf(UploadedFile::class), FileType('application/pdf')] public array $attachments = [],
    ) {}
}

public function store(AvatarInput $input, Disk $disk): Avatar
{
    $path = $disk->putFile('avatars', $input->avatar);   // "avatars/3f9c…e1.png"
    // …
}
```

Files arrive as `multipart/form-data`, with the other fields beside them. `FileType` reads the type from the file's bytes, not its name or the type the client claimed, and takes wildcards such as `image/*`. `MaxFileSize` counts kilobytes. Both take a `message`, and on a list every file must pass. A file sent as JSON, or one PHP couldn't receive whole, such as one over `upload_max_filesize`, fails validation with a message saying why.

The OpenAPI document gives a route with files a `multipart/form-data` body and each file `format: binary`. The TypeScript client takes a `Blob` or `File` for each one and sends a `FormData`. In tests, `$this->fakeFile('me.png', $bytes)` makes an upload, and `post()` sends a multipart request when the data holds one.

Type-hint `Legaci\Storage\Disk` for the default disk, or `Legaci\Storage\Storage` and call `disk('s3')` for another. `putFile()` stores an upload under a random name whose extension also comes from its bytes, so `shell.php` holding a PNG is saved as `.png`. A disk also has `put()`, `get()`, `exists()`, `delete()`, `size()`, `readStream()`, `url()` when its config sets a `url`, and `filesystem()` for the rest of Flysystem. While a [tenant](#multi-tenancy) is set, its files are kept under `tenants/{id}/`, except through `filesystem()`, which always sees the whole disk.

`config/storage.php` names the disks. A `local` disk keeps files under its `root`, `storage/app` by default. Any other disk gives an `adapter` closure that returns a [Flysystem](https://flysystem.thephpleague.com) adapter, so S3, Google Cloud Storage, and SFTP work once their Flysystem package is installed:

```php
's3' => [
    'adapter' => fn () => new AwsS3V3Adapter(new S3Client([...]), env('AWS_BUCKET')),
    'url' => env('AWS_URL'),
],
```

## Queues

Push slow work, such as sending email or calling another API, onto a queue, and answer the request at once. A job is any serializable class with a `handle()` method, whose dependencies are injected when it runs:

```php
#[Tries(3, backoff: [10, 60])]
final class SendWelcomeEmail
{
    public function __construct(public int $userId) {}

    public function handle(Mailer $mailer, Connection $db): void { /* ... */ }

    public function failed(Throwable $e): void { /* optional: after the last try */ }
}

$queue->push(new SendWelcomeEmail($user->id));
$queue->push(new SendReminder($id), delay: 3600, queue: 'mail');
```

`php legaci queue:work` runs jobs until it's stopped. Run it under a process manager such as systemd or supervisord, as many copies as you like. `--queue=high,default` checks queues in that order before each job, and `--max-jobs`, `--max-time`, and `--memory` make it exit so the manager starts a fresh one. On SIGTERM it finishes the running job, then stops. A worker keeps the app in memory, as worker mode does, and clears each job's state afterwards, so a job can't leak a signed-in user or changed config into the next.

A job runs once unless `#[Tries]` allows more, waiting its `backoff` seconds before each retry. A job that fails for good moves to the `failed_jobs` table, and its `failed()` method runs. `php legaci queue:failed` lists them, and `queue:retry 4 7` or `queue:retry all` queues them again.

The `database` connection keeps jobs in a `jobs` table, which the starter's migration creates, so every server shares one queue with no other service to run. A job pushed inside a transaction appears only when the transaction commits. Each job is claimed by one worker. If its worker dies, the job runs again after `queue.retry_after` seconds (90 by default), so keep jobs shorter than that, and make them safe to run twice. Jobs are stored serialized, so keep the table out of reach of anyone you wouldn't let run code. The `redis` connection keeps waiting jobs in [Redis](#redis) instead, which takes the polling load off the database for busy queues, and works the same way: one worker per claim, delays, retries, `retry_after`, and a job pushed inside a transaction reaching Redis only when the transaction commits. Failed jobs still go to the `failed_jobs` table, so `queue:failed` and `queue:retry` work with either. The `sync` connection runs each job at once, inside the request, which suits development. In tests, run what a request queued with `$this->command('queue:work', ['--stop-when-empty' => true])`.

## Mail

Type-hint `Legaci\Mail\Mailer` and send a Symfony `Email`:

```php
$mailer->send((new Email())->to($user->email)->subject('Welcome')->text("Hi {$user->name}."));
$mailer->queue($receipt);   // sent by queue:work instead of in this request
```

`queue()` sends from a [queue](#queues) worker, so a slow or broken mail server never slows a request; while the server is down, the email gets three more tries over about six minutes. An email without a From address gets `mail.from`.

`config/mail.php` sets `dsn`. `smtp://user:pass@smtp.example.com:587` sends over SMTP, and every transport [Symfony Mailer](https://symfony.com/doc/current/mailer.html) supports works too, such as `sendmail://default`, `failover(...)`, or a provider such as `ses+api://...` once its bridge package is installed. `log://default`, the default, writes each email to the log instead, for development. `array://default` keeps them in memory for tests, where `$this->sentEmails()` returns them. In a worker, the SMTP connection stays open across requests.

## Webhooks

Tell other systems when something happens by sending them a webhook. Describe each event as a class, with the event's name in `#[Webhook]`, and list it in its module's `$webhooks`:

```php
/**
 * Sent when an invoice is paid in full.
 */
#[Webhook('invoice.paid')]
final class InvoicePaid
{
    public function __construct(public int $invoiceId, public int $amount, public DateTimeImmutable $paidAt) {}
}

// BillingModule
protected array $webhooks = [InvoicePaid::class];
```

Then type-hint `Legaci\Webhooks\Webhooks` and send one to each endpoint that wants it. You keep the endpoints, such as in a table of customers' URLs and secrets, and Legaci delivers:

```php
$webhooks->send($endpoint->url, $endpoint->secret, new InvoicePaid($invoice->id, $invoice->total, $invoice->paidAt));
```

Deliveries go out from a [queue](#queues) worker, so a slow receiver never slows a request. A receiver that doesn't answer 2xx within 15 seconds gets seven more tries over about seven and a half hours. Every try has the same `webhook-id`, so the receiver can skip one it already handled. After the last try, the delivery moves to the failed jobs table, where `queue:retry` can send it again, and the app gets a `Legaci\Webhooks\WebhookFailed` event. Listen for it to tell the customer or turn their endpoint off.

Webhooks follow the [Standard Webhooks](https://www.standardwebhooks.com) spec, so receivers can check them with its libraries in any language. The body is `{"type": "invoice.paid", "timestamp": "...", "data": {...}}`, with fields named as in API responses. The `webhook-signature` header carries an HMAC-SHA256 of the ID, the timestamp, and the body, made with the endpoint's secret. Use any secret string, or the spec's `whsec_` form. A Legaci app receiving webhooks checks them with `Signature::verify($secret, $request->headers->all(), $request->getContent())`, which also rejects deliveries more than five minutes old, so they can't be replayed.

Receivers on private networks, such as `127.0.0.1`, `10.0.0.0/8`, or the cloud metadata address `169.254.169.254`, are refused, because webhook URLs usually come from customers. To send to a receiver on your own machine during development, set `allow_private_networks` to `true` in `config/webhooks.php`. The OpenAPI document lists every module's events under `webhooks`, with their payloads, and the TypeScript client exports the payload types.

## Scheduled tasks

Run work on a timetable, such as a nightly report or pruning old rows. A task is an invokable class with `#[Scheduled]`, whose dependencies are injected when it runs:

```php
#[Scheduled(every: 'day', at: '03:00')]
final class PruneOldExports
{
    public function __invoke(Connection $db): void { /* ... */ }
}

// ReportsModule
protected array $schedule = [PruneOldExports::class];
```

`every` takes `minute`, `hour`, `day`, `week` (Sundays), or `month` (the 1st), and `at` takes `HH:MM`, or `:MM` for every hour. For anything else, give a cron expression, as in `#[Scheduled(cron: '*/15 8-18 * * 1-5')]`. Times are in `app.timezone`. Outside modules, add tasks in a service provider with `$schedule->add(PruneOldExports::class)`.

Have cron run `php legaci schedule:run` every minute; it runs the tasks that are due, one after another:

```
* * * * * cd /var/www/app && php legaci schedule:run >> /dev/null 2>&1
```

Where cron isn't available, such as in a container, run `php legaci schedule:work` under a process manager instead; it does the same at the start of every minute until stopped. `schedule:list` shows each task and when it runs next.

A task runs once a minute however many servers run the schedule, and never alongside its own previous run, which it skips instead. Both use locks in the cache, so with more than one server, keep the cache on the database store. A run that dies holds its lock for at most an hour. A task that fails is logged, the rest still run, and `schedule:run` exits with 1.

With [multi-tenancy](#multi-tenancy), `#[Scheduled(every: 'day', at: '03:00', eachTenant: true)]` runs a task once for every tenant, in ID order, acting for it as `Tenancy::run()` does: its queries are that tenant's, and it can type-hint `Tenant`. A tenant whose run fails is logged and the next one still runs. `schedule:list` marks these tasks "each tenant".

Hand slow work to a [queue](#queues) job, so one task doesn't hold up the others.

The framework schedules one task itself: every hour, it deletes expired entries from the database cache, such as old rate limit counts and idempotency keys, which otherwise stay in the table.

## Deploying

Run `php legaci optimize` when you deploy. It writes `bootstrap/cache/routes.php`, which holds every discovered controller route and the compiled route matcher, so a request no longer scans `app/` or compiles routes. OPcache keeps the file in memory. This matters most under PHP-FPM or FrankenPHP's classic mode, where the app boots on every request; on one CPU it roughly tripled throughput for a 64-route app.

While the cache exists, new or changed controllers aren't picked up, so don't run it in development, and run `php legaci optimize:clear` if you did. Routes defined in code, such as the health check or a routes file, are still checked against the cache, and the routes recompile when they differ.

### Health checks

`withRouting()` takes two health routes, for the two questions an orchestrator such as Kubernetes or a load balancer asks:

```php
->withRouting(controllers: __DIR__.'/../app', health: '/up', ready: '/ready')
```

`/up` answers `{"status": "ok"}` whenever PHP can answer at all, so use it as the liveness probe: if it fails, restart the worker. `/ready` checks what the app needs to serve requests, and answers 503 when any check fails, so use it as the readiness probe: if it fails, send traffic elsewhere until it recovers. Restarting a worker doesn't fix a database that's down, so keep the two apart.

```json
{"status": "failing", "checks": {"database": "ok", "cache": "ok", "payments": "failing"}}
```

Legaci checks the database and the cache store, and Redis when the queue uses it. The response names a failing check but not why, since it's public; the reason goes to the log. Add your own checks in a service provider's `boot()`, with their dependencies injected; a check fails by throwing or returning `false`:

```php
public function boot(Health $health): void
{
    $health->check('payments', fn (PaymentGateway $gateway) => $gateway->ping());
    $health->forget('database'); // an API without a database
}
```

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

## Performance

In FrankenPHP's worker mode, Legaci answers more requests per second than a Symfony 8.2 app tuned for speed, while doing more work per request: Symfony's actions decode, validate, and encode by hand, and Legaci's go through typed input classes, validation, and output classes, and give every GET an ETag.

| Route | Legaci 0.15 | Symfony 8.2, tuned | Legaci's lead |
| --- | --- | --- | --- |
| `GET /`, a small JSON object | 6,640 req/s | 4,900 req/s | 36% |
| `GET /notes/7`, an output class | 6,260 req/s | 4,500 req/s | 39% |
| `POST /notes`, a validated input class | 5,530 req/s | 3,860 req/s | 43% |

Each app routes among 64 routes: the same three, plus Legaci's starter routes (or stand-ins for them in Symfony) and 55 more. Each runs on one CPU with `APP_ENV=production` (or `prod`) and an authoritative class map, and Legaci's has run `php legaci optimize`. [wrk](https://github.com/wg/wrk) sends requests over 16 connections from a second CPU for 15 seconds, and each number is the mean of four runs, alternating between the apps. The machine was a 4-CPU cloud sandbox running PHP 8.5 in FrankenPHP 1.14, where results vary by up to 20% between runs, so compare the numbers with each other, not with your server.

Between versions, requests through the HTTP kernel alone, without the server, cost:

| Route | Legaci 0.7.1 | Legaci 0.15 |
| --- | --- | --- |
| `GET /` | 35.9 µs | 37.1 µs |
| `GET /notes/7` | 40.0 µs | 39.4 µs |
| `POST /notes` | 44.6 µs | 46.6 µs |

Each is the mean of three rounds, alternating between the versions, and rounds of one version vary by about 4 µs, so nothing added since 0.7.1 costs a measurable amount on these routes. Tracing and metrics cost a boolean check per request until you install the OpenTelemetry SDK.

## The `legaci` tool

Command classes in `app/Console/Commands` are discovered automatically:

```php
class SendReport extends Command
{
    protected string $signature = 'report:send {user : The user ID} {--queue=default}';

    public function handle(ReportMailer $mailer): int { /* ... */ }
}
```

Built in: `serve`, `route:list`, `make:controller Users/UserController`, `make:module`, `modules:check`, `make:migration`, `migrate`, `migrate:rollback`, `db:seed`, `queue:work`, `queue:failed`, `queue:retry`, `schedule:run`, `schedule:work`, `schedule:list`, `token:create`, `optimize`, `openapi:export`, and `sdk:typescript`.

## Tests

```bash
composer test
```

The database tests run on SQLite by default. To run them on MySQL, Postgres, and Redis too, point these at empty databases the tests may write to:

```bash
LEGACI_TEST_MYSQL=mysql://legaci:legaci@127.0.0.1:3306/legaci_test \
LEGACI_TEST_PGSQL=pgsql://legaci:legaci@127.0.0.1:5432/legaci_test \
LEGACI_TEST_REDIS=redis://127.0.0.1:6379/15 \
composer test
```

Static analysis runs [PHPStan](https://phpstan.org) at level 8:

```bash
composer analyse
```

Both run on every push and pull request in GitHub Actions, on PHP 8.2 and 8.4, with MariaDB, Postgres, and Redis.
