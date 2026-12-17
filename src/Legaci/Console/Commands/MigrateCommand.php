<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Database\Connection;
use Legaci\Database\Migrator;
use Legaci\Modules\Modules;

class MigrateCommand extends Command
{
    protected string $signature = 'migrate {--module= : Run only this module\'s migrations}';

    protected string $description = 'Run the SQL migrations of the app and its modules that have not run yet';

    public function handle(Migrator $migrator, Connection $db): int
    {
        if (($name = $this->option('module')) !== null) {
            $module = $this->app->bound(Modules::class) ? $this->app->make(Modules::class)->get($name) : null;

            if ($module === null) {
                $this->error("No module named [$name].");

                return self::FAILURE;
            }

            $migrator = new Migrator($db, [$module->path('database/migrations')]);
        }

        $ran = $migrator->run();

        foreach ($ran as $name) {
            $this->line("Migrated <info>$name</info>");
        }

        $this->info($ran === [] ? 'Nothing to migrate.' : sprintf('Ran %d migration%s.', count($ran), count($ran) === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
