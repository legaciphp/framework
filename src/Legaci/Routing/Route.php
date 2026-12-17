<?php

namespace Legaci\Routing;

use Closure;
use Symfony\Component\Routing\Route as SymfonyRoute;

class Route
{
    protected string $name = '';

    /** @var list<string> */
    protected array $middleware = [];

    /** @var array<string, string> */
    protected array $wheres = [];

    protected ?int $status = null;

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

    public function getStatus(): ?int
    {
        return $this->status;
    }

    public function getName(): ?string
    {
        return $this->name === '' ? null : $this->name;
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

        $path = preg_replace_callback('/\{(\w+)\?\}/', function (array $match) use (&$defaults) {
            $defaults[$match[1]] = null;

            return '{'.$match[1].'}';
        }, $this->uri);

        $methods = in_array('GET', $this->methods, true) ? [...$this->methods, 'HEAD'] : $this->methods;

        return new SymfonyRoute($path, $defaults, $this->wheres, methods: array_unique($methods));
    }
}
