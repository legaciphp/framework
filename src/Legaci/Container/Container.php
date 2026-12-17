<?php

namespace Legaci\Container;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * The service container: bindings are resolved at runtime and any
 * concrete class can be built without registration through reflection.
 */
class Container implements ContainerInterface
{
    protected static ?Container $instance = null;

    /** @var array<string, array{concrete: Closure, shared: bool}> */
    protected array $bindings = [];

    /** @var array<string, mixed> */
    protected array $instances = [];

    /** @var array<string, string> */
    protected array $aliases = [];

    /** @var list<string> Bindings shared only within one request. */
    protected array $scoped = [];

    /** @var list<string> Classes currently being built, to detect cycles. */
    protected array $buildStack = [];

    public static function getInstance(): static
    {
        return static::$instance ??= new static();
    }

    public static function setInstance(?Container $container): ?Container
    {
        return static::$instance = $container;
    }

    public function bind(string $abstract, Closure|string|null $concrete = null, bool $shared = false): void
    {
        $abstract = $this->getAlias($abstract);
        unset($this->instances[$abstract]);

        $concrete ??= $abstract;

        if (! $concrete instanceof Closure) {
            $concrete = fn (Container $container, array $parameters = []) => $abstract === $concrete
                ? $container->build($concrete, $parameters)
                : $container->make($concrete, $parameters);
        }

        $this->bindings[$abstract] = compact('concrete', 'shared');
    }

    public function singleton(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->bind($abstract, $concrete, true);
    }

    /**
     * Share one instance for the rest of the current request. A long-running
     * worker forgets it after each request, so the next request gets a fresh
     * one: use it for anything that holds the request, the user, or other
     * per-request state.
     */
    public function scoped(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->scoped[] = $this->getAlias($abstract);
        $this->singleton($abstract, $concrete);
    }

    public function forgetScopedInstances(): void
    {
        foreach ($this->scoped as $abstract) {
            unset($this->instances[$abstract]);
        }
    }

    public function forgetInstance(string $abstract): void
    {
        unset($this->instances[$this->getAlias($abstract)]);
    }

    public function instance(string $abstract, mixed $instance): mixed
    {
        $this->instances[$this->getAlias($abstract)] = $instance;

        return $instance;
    }

    public function alias(string $abstract, string $alias): void
    {
        $this->aliases[$alias] = $abstract;
    }

    public function getAlias(string $abstract): string
    {
        return isset($this->aliases[$abstract]) ? $this->getAlias($this->aliases[$abstract]) : $abstract;
    }

    public function bound(string $abstract): bool
    {
        $abstract = $this->getAlias($abstract);

        return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]);
    }

    public function has(string $id): bool
    {
        return $this->bound($id) || class_exists($id);
    }

    public function get(string $id): mixed
    {
        return $this->make($id);
    }

    /**
     * Resolve a type from the container. $parameters override constructor
     * arguments by name.
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        $abstract = $this->getAlias($abstract);

        if (isset($this->instances[$abstract]) && $parameters === []) {
            return $this->instances[$abstract];
        }

        if (isset($this->bindings[$abstract])) {
            $binding = $this->bindings[$abstract];
            $object = ($binding['concrete'])($this, $parameters);

            if ($binding['shared'] && $parameters === []) {
                $this->instances[$abstract] = $object;
            }

            return $object;
        }

        return $this->build($abstract, $parameters);
    }

    /**
     * Instantiate a concrete class, autowiring its constructor.
     */
    public function build(string $concrete, array $parameters = []): object
    {
        if (! class_exists($concrete)) {
            throw new BindingResolutionException(interface_exists($concrete)
                ? "Target [$concrete] is an interface and is not bound."
                : "Target class [$concrete] does not exist.");
        }

        $reflector = new ReflectionClass($concrete);

        if (! $reflector->isInstantiable()) {
            throw new BindingResolutionException("Target [$concrete] is not instantiable.");
        }

        if (in_array($concrete, $this->buildStack, true)) {
            throw new BindingResolutionException(
                'Circular dependency detected: '.implode(' -> ', [...$this->buildStack, $concrete])
            );
        }

        $constructor = $reflector->getConstructor();

        if ($constructor === null) {
            return new $concrete();
        }

        $this->buildStack[] = $concrete;

        try {
            return $reflector->newInstanceArgs($this->resolveParameters($constructor, $parameters));
        } finally {
            array_pop($this->buildStack);
        }
    }

    /**
     * Call a closure, [object|class, method] pair, invokable, or "Class@method"
     * string, injecting its dependencies.
     */
    public function call(callable|array|string $callback, array $parameters = []): mixed
    {
        if (is_string($callback) && str_contains($callback, '@')) {
            $callback = explode('@', $callback, 2);
        }

        if (is_array($callback) && is_string($callback[0])) {
            $callback[0] = $this->make($callback[0]);
        }

        if (is_object($callback) && ! $callback instanceof Closure) {
            $callback = [$callback, '__invoke'];
        }

        $reflector = is_array($callback)
            ? new ReflectionMethod($callback[0], $callback[1])
            : new ReflectionFunction(Closure::fromCallable($callback));

        return $callback(...$this->resolveParameters($reflector, $parameters));
    }

    protected function resolveParameters(ReflectionFunctionAbstract $function, array $parameters): array
    {
        $arguments = [];

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }

            $arguments[] = $this->resolveParameter($parameter, $parameters, $function);
        }

        return $arguments;
    }

    protected function resolveParameter(ReflectionParameter $parameter, array $parameters, ReflectionFunctionAbstract $function): mixed
    {
        $name = $parameter->getName();
        $type = $parameter->getType();
        $class = $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;

        if (array_key_exists($name, $parameters)) {
            return $parameters[$name];
        }

        if ($class !== null) {
            foreach ($parameters as $value) {
                if ($value instanceof $class) {
                    return $value;
                }
            }

            if ($this->bound($class) || ! $parameter->isDefaultValueAvailable()) {
                return $this->make($class);
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($type?->allowsNull()) {
            return null;
        }

        $owner = $function instanceof ReflectionMethod ? $function->class.'::'.$function->getName() : $function->getName();

        throw new BindingResolutionException("Unresolvable dependency [\${$name}] in [$owner].");
    }
}
