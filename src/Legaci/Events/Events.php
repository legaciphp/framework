<?php

namespace Legaci\Events;

use Legaci\Container\Container;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Dispatches events to listeners in the same request, on Symfony's
 * EventDispatcher. Type-hint Psr\EventDispatcher\EventDispatcherInterface to
 * dispatch:
 *
 *     $events->dispatch(new PostPublished($post->id));
 *
 * A listener is an invokable class, built from the container each time it
 * runs, so it can't keep state from one request to the next:
 *
 *     final class NotifyFollowers
 *     {
 *         public function __invoke(PostPublished $event): void { ... }
 *     }
 */
final class Events implements EventDispatcherInterface
{
    private EventDispatcher $dispatcher;

    public function __construct(private Container $container)
    {
        $this->dispatcher = new EventDispatcher();
    }

    /**
     * @param  class-string  $event
     * @param  class-string|callable  $listener  An invokable class or a callable
     */
    public function listen(string $event, string|callable $listener, int $priority = 0): void
    {
        $this->dispatcher->addListener($event, is_string($listener) && class_exists($listener)
            ? fn (object $event) => $this->container->make($listener)($event)
            // @phpstan-ignore callable.nonCallable (a string that isn't a class is a function name)
            : fn (object $event) => $listener($event), $priority);
    }

    /**
     * @template T of object
     *
     * @param  T  $event
     * @return T
     */
    public function dispatch(object $event): object
    {
        return $this->dispatcher->dispatch($event, $event::class);
    }

    public function hasListeners(string $event): bool
    {
        return $this->dispatcher->hasListeners($event);
    }
}
