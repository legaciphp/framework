<?php

namespace Legaci\Database;

use Legaci\Modules\Module;
use Legaci\Telemetry\Telemetry;
use Legaci\Modules\Modules;
use Legaci\Support\ServiceProvider;

class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * Used when config/database.php is missing: SQLite in storage, in WAL
     * mode so readers don't block the writer.
     */
    public const DEFAULTS = [
        'driver' => 'sqlite',
        'pragmas' => ['journal_mode' => 'wal', 'synchronous' => 'normal', 'busy_timeout' => 5000, 'foreign_keys' => 'on'],
    ];

    public function register(): void
    {
        // One connection per worker, opened on first use and kept across
        // requests; Connection::reset() rolls back what a request left open.
        $this->app->singleton(Connection::class, fn ($app) => new Connection(
            $app->make('config')->get('database') ?? self::DEFAULTS + ['database' => $app->storagePath('database.sqlite')],
            telemetry: $app->make(Telemetry::class),
        ));
        $this->app->alias(Connection::class, 'db');
        $this->app->bind(Migrator::class, fn ($app) => new Migrator($app->make(Connection::class), [
            $app->basePath('database/migrations'),
            ...array_map(
                fn (Module $module) => $module->path('database/migrations'),
                array_values($app->bound(Modules::class) ? $app->make(Modules::class)->all() : []),
            ),
        ]));
    }
}
