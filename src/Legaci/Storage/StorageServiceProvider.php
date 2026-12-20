<?php

namespace Legaci\Storage;

use Legaci\Support\ServiceProvider;
use Legaci\Tenancy\Tenancy;

class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Disks hold only their connections, so one set serves every request in a worker.
        $this->app->singleton(Storage::class, fn ($app) => new Storage($app->make('config'), $app->storagePath('app'), $app->make(Tenancy::class)));
        $this->app->bind(Disk::class, fn ($app) => $app->make(Storage::class)->disk());
    }
}
