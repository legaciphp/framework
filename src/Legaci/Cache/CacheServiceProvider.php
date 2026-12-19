<?php

namespace Legaci\Cache;

use Legaci\Database\Connection;
use Legaci\Support\ServiceProvider;
use LogicException;

class CacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per worker: an array store keeps its values across requests on purpose.
        $this->app->singleton(Store::class, fn ($app) => match ($store = $app->make('config')->get('cache.store', 'array')) {
            'array' => new ArrayStore(),
            'database' => new DatabaseStore($app->make(Connection::class), (string) $app->make('config')->get('cache.table', 'cache_entries')),
            default => class_exists($store) ? $app->make($store) : throw new LogicException("Unknown cache store [$store]; use \"database\", \"array\", or a Store class."),
        });

        $this->app->singleton(Cache::class);
    }
}
