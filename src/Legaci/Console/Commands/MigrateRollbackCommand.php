<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Database\Migrator;
use LogicException;

class MigrateRollbackCommand extends Command
{
    protected string $signature = 'migrate:rollback {--step=1 : How many migrate runs to undo}';

    protected string $description = 'Undo the last run of migrations with their "-- down" SQL';

    public function handle(Migrator $migrator): int
    {
        try {
            $undone = $migrator->rollback(max(1, (int) $this->option('step')));
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($undone as $name) {
            $this->line("Rolled back <info>$name</info>");
        }

        $this->info($undone === [] ? 'Nothing to roll back.' : sprintf('Rolled back %d migration%s.', count($undone), count($undone) === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
