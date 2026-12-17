<?php

namespace Legaci\Support\Facades;

use Legaci\Foundation\Application;
use RuntimeException;

/**
 * A static proxy to a service in the container: Route::get(...) calls
 * get(...) on the router the container resolves.
 */
abstract class Facade
{
    protected static ?Application $app = null;

    abstract protected static function getFacadeAccessor(): string;

    public static function setFacadeApplication(?Application $app): void
    {
        static::$app = $app;
    }

    public static function getFacadeRoot(): object
    {
        if (static::$app === null) {
            throw new RuntimeException('A facade root has not been set.');
        }

        return static::$app->make(static::getFacadeAccessor());
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return static::getFacadeRoot()->$method(...$arguments);
    }
}
