<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class OptimizeClearCommand extends Command
{
    protected string $signature = 'optimize:clear';

    protected string $description = 'Remove the route cache, so controllers are discovered on each boot again';

    public function handle(): int
    {
        $path = $this->app->routeCachePath();

        if (is_file($path)) {
            unlink($path);
        }

        $this->info('Route cache cleared.');

        return self::SUCCESS;
    }
}
