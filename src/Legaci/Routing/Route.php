<?php

namespace Legaci\Routing;

use Closure;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use Symfony\Component\Routing\Route as SymfonyRoute;

class Route
{
    protected string $name = '';

    /** @var list<string> */
    protected array $middleware = [];

    /** @var array<string, string> */
    protected array $wheres = [];

    protected ?int $status = null;

    protected ?string $host = null;

    /** @var list<int> */
    protected array $errors = [];

    protected ?string $version = null;

    /** @var array{since: string, sunset: ?string, link: ?string}|null */
    protected ?array $deprecation = null;

    /**
     * @param  list<string>  $methods
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $uri,
        public readonly mixed $action,
    ) {
    }

    /**
     * Name the route. Inside a group with an "as" prefix, the name is
     * appended to that prefix, so ->name('show') becomes "users.show".
     */
    public function name(string $name): static
    {
        $this->name .= $name;

        return $this;
    }

    public function middleware(string|array $middleware): static
    {
        array_push($this->middleware, ...(array) $middleware);

        return $this;
    }

    /**
     * Constrain parameters with regular expressions: ->where('id', '[0-9]+').
     */
    public function where(string|array $name, ?string $expression = null): static
    {
        $this->wheres = array_merge($this->wheres, is_array($name) ? $name : [$name => $expression]);

        return $this;
    }

    public function whereNumber(string ...$names): static
    {
        return $this->where(array_fill_keys($names, '[0-9]+'));
    }

    /**
     * The status code for responses built from what the action returns,
     * such as 201 for an endpoint that creates something.
     */
    public function status(int $status): static
    {
        $this->status = $status;

        return $this;
    }

    /**
     * Error statuses the action itself answers, such as 404 from
     * abort(404), so the OpenAPI document lists them. Statuses from the
     * framework, such as 401 from auth and 422 from input, are listed already.
     *
     * @param  list<int>  $statuses
     */
    public function errors(array $statuses): static
    {
        foreach ($statuses as $status) {
            // @phpstan-ignore function.alreadyNarrowedType (checks callers that pass non-integers despite the PHPDoc)
            if (! is_int($status) || $status < 400 || $status > 599) {
                throw new InvalidArgumentException('Route errors must be HTTP error statuses from 400 to 599, got '.json_encode($status).'.');
            }
        }

        $this->errors = array_values(array_unique([...$this->errors, ...$statuses]));

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Mark the route deprecated since $since, going away on $sunset, with
     * $link to a page that says what to use instead. Dates are YYYY-MM-DD.
     */
    public function deprecated(string $since, ?string $sunset = null, ?string $link = null): static
    {
        $this->deprecation = self::deprecation($since, $sunset, $link);

        return $this;
    }

    /**
     * @return array{since: string, sunset: ?string, link: ?string}|null
     */
    public function getDeprecation(): ?array
    {
        return $this->deprecation;
    }

    /**
     * Check a deprecation's dates and link.
     *
     * @return array{since: string, sunset: ?string, link: ?string}
     */
    public static function deprecation(string $since, ?string $sunset = null, ?string $link = null): array
    {
        foreach (['since' => $since, 'sunset' => $sunset] as $name => $date) {
            $parsed = $date === null ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

            if ($date !== null && ($parsed === false || $parsed->format('Y-m-d') !== $date)) {
                throw new InvalidArgumentException("A deprecation's $name must be a date such as 2027-06-30, not [$date].");
            }
        }

        if ($sunset !== null && $sunset <= $since) {
            throw new InvalidArgumentException("A deprecation's sunset [$sunset] must come after its since [$since].");
        }

        if ($link !== null && ! preg_match('#^https?://[^\s<>"]+$#', $link)) {
            throw new InvalidArgumentException("A deprecation's link must be an http or https URL, not [$link].");
        }

        return ['since' => $since, 'sunset' => $sunset, 'link' => $link];
    }

    /**
     * Match the route only on this host, such as "admin.example.com".
     */
    public function host(?string $host): static
    {
        $this->host = $host;

        return $this;
    }

    public function getHost(): ?string
    {
        return $this->host;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function getWheres(): array
    {
        return $this->wheres;
    }

    /**
     * Reflect the action: a closure, [class, method], "Class@method", or an
     * invokable class name.
     */
    public function reflectAction(): ReflectionFunctionAbstract
    {
        $action = $this->action;

        if (is_string($action)) {
            $action = str_contains($action, '@') ? explode('@', $action, 2) : [$action, '__invoke'];
        }

        return is_array($action) ? new ReflectionMethod($action[0], $action[1]) : new ReflectionFunction($action);
    }

    /**
     * The API version this copy of a versioned route serves, such as "v2".
     */
    public function version(?string $version): static
    {
        $this->version = $version;

        return $this;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    /**
     * The route's name; a versioned route's starts with its version, as in
     * "v2.notes.index".
     */
    public function getName(): ?string
    {
        return $this->name === '' ? null : ($this->version === null ? '' : "$this->version.").$this->name;
    }

    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    public function getActionName(): string
    {
        return match (true) {
            $this->action instanceof Closure => 'Closure',
            is_array($this->action) => implode('@', $this->action),
            default => (string) $this->action,
        };
    }

    /**
     * Compile to a Symfony route. An optional "{id?}" becomes "{id}"
     * with a null default.
     */
    public function toSymfonyRoute(int $index): SymfonyRoute
    {
        $defaults = ['_index' => $index];

        $path = (string) preg_replace_callback('/\{(\w+)\?\}/', function (array $match) use (&$defaults) {
            $defaults[$match[1]] = null;

            return '{'.$match[1].'}';
        }, $this->uri);

        $methods = in_array('GET', $this->methods, true) ? [...$this->methods, 'HEAD'] : $this->methods;

        return new SymfonyRoute($path, $defaults, $this->wheres, host: $this->host ?? '', methods: array_unique($methods));
    }
}
