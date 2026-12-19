<?php

namespace Legaci\Queue;

use Legaci\Database\Connection;
use Legaci\Support\ServiceProvider;

class QueueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Holds only its config and the connection, so one serves every request.
        $this->app->singleton(Queue::class, fn ($app) => new Queue($app, $app->make(Connection::class), (array) $app->make('config')->get('queue', [])));
        $this->app->singleton(Worker::class);
    }
}
