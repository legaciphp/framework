<?php

namespace Legaci\Pipeline;

use Closure;
use Legaci\Container\Container;

/**
 * Passes an object through a stack of pipes, each of which may act on it
 * before or after calling $next. Pipes are closures, objects with handle(),
 * or class names resolved from the container, optionally with parameters:
 * "App\Http\Middleware\EnsureRole:admin,editor".
 */
class Pipeline
{
    protected mixed $passable;

    protected array $pipes = [];

    public function __construct(protected Container $container)
    {
    }

    public function send(mixed $passable): static
    {
        $this->passable = $passable;

        return $this;
    }

    public function through(array $pipes): static
    {
        $this->pipes = $pipes;

        return $this;
    }

    public function then(Closure $destination): mixed
    {
        $pipeline = array_reduce(
            array_reverse($this->pipes),
            fn (Closure $next, mixed $pipe) => fn (mixed $passable) => $this->runPipe($pipe, $passable, $next),
            $destination,
        );

        return $pipeline($this->passable);
    }

    protected function runPipe(mixed $pipe, mixed $passable, Closure $next): mixed
    {
        if ($pipe instanceof Closure) {
            return $pipe($passable, $next);
        }

        $parameters = [];

        if (is_string($pipe)) {
            $parts = explode(':', $pipe, 2);
            [$class, $arguments] = [$parts[0], $parts[1] ?? null];
            $parameters = $arguments === null ? [] : explode(',', $arguments);
            $pipe = $this->container->make($class);
        }

        return $pipe->handle($passable, $next, ...$parameters);
    }
}
