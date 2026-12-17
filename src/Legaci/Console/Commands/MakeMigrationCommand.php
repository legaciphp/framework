<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class MakeMigrationCommand extends Command
{
    protected string $signature = 'make:migration {name : What it does, such as create_notes} {--module= : Put it in this module}';

    protected string $description = 'Create an empty SQL migration in database/migrations';

    public function handle(): int
    {
        $name = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($this->argument('name'))), '_');
        $module = $this->option('module');
        $directory = $this->app->basePath(($module === null ? '' : "modules/$module/").'database/migrations');

        if ($module !== null && ! is_dir($this->app->basePath("modules/$module/src"))) {
            $this->error("No module named [$module].");

            return self::FAILURE;
        }
        $path = $directory.'/'.gmdate('Y_m_d_His')."_$name.sql";

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, "-- $name\n\n");
        $this->info("Migration [$path] created successfully.");

        return self::SUCCESS;
    }
}
