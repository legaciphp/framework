<?php

namespace Legaci\Storage;

use Legaci\Support\ServiceProvider;

class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Disks hold only their connections, so one set serves every request in a worker.
        $this->app->singleton(Storage::class, fn ($app) => new Storage($app->make('config'), $app->storagePath('app')));
        $this->app->bind(Disk::class, fn ($app) => $app->make(Storage::class)->disk());
    }
}
