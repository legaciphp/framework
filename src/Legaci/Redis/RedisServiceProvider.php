<?php

namespace Legaci\Redis;

use Legaci\Support\ServiceProvider;

class RedisServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One connection per worker, kept across requests and jobs.
        $this->app->singleton(Redis::class, fn ($app) => new Redis((array) $app->make('config')->get('redis', [])));
    }
}
