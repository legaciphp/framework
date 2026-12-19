<?php

namespace Legaci\Log;

use Legaci\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class LogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Holds only where and how to write, so one serves every request in a worker.
        $this->app->singleton(LoggerInterface::class, function ($app) {
            $config = $app->make('config');

            return new Logger(
                (string) $config->get('logging.path', $app->storagePath('logs/legaci.log')),
                (string) $config->get('logging.format', 'line'),
                (string) $config->get('logging.level', 'debug'),
            );
        });
    }
}
