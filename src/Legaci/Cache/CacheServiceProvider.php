<?php

namespace Legaci\Cache;

use Legaci\Database\Connection;
use Legaci\Redis\Redis;
use Legaci\Support\ServiceProvider;
use Legaci\Tenancy\Tenancy;
use LogicException;

class CacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per worker: an array store keeps its values across requests on purpose.
        $this->app->singleton(Store::class, fn ($app) => match ($store = $app->make('config')->get('cache.store', 'array')) {
            'array' => new ArrayStore(),
            'database' => new DatabaseStore($app->make(Connection::class), (string) $app->make('config')->get('cache.table', 'cache_entries')),
            'redis' => new RedisStore($app->make(Redis::class)),
            default => class_exists($store) ? $app->make($store) : throw new LogicException("Unknown cache store [$store]; use \"database\", \"redis\", \"array\", or a Store class."),
        });

        // Reads the current tenant on every call, so one serves every request.
        $this->app->singleton(Cache::class, fn ($app) => new Cache($app->make(Store::class), $app->make(Tenancy::class)));
    }
}
