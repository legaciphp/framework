<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Database\Migrator;

class MigrateCommand extends Command
{
    protected string $signature = 'migrate';

    protected string $description = 'Run the SQL migrations in database/migrations that have not run yet';

    public function handle(Migrator $migrator): int
    {
        $ran = $migrator->run();

        foreach ($ran as $name) {
            $this->line("Migrated <info>$name</info>");
        }

        $this->info($ran === [] ? 'Nothing to migrate.' : sprintf('Ran %d migration%s.', count($ran), count($ran) === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
