<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Queue\Queue;

class QueueFailedCommand extends Command
{
    protected string $signature = 'queue:failed';

    protected string $description = 'List the jobs that failed for good';

    public function handle(Queue $queue): int
    {
        $failed = $queue->failed();

        if ($failed === []) {
            $this->info('No failed jobs.');

            return self::SUCCESS;
        }

        $this->output->table(['ID', 'Queue', 'Job', 'Failed at', 'Error'], array_map(fn (array $row) => [
            $row['id'],
            $row['queue'],
            // A traced job is stored inside a Traced wrapper, whose first property is the job.
            preg_match('/^O:\d+:"(?:Legaci\\\\Queue\\\\Traced":\d+:\{s:3:"job";O:\d+:")?([^"]+)"/', $row['payload'], $class) ? $class[1] : '?',
            $row['failed_at'],
            strtok($row['exception'], "\n"),
        ], $failed));

        $this->line("Run <info>php legaci queue:retry {$failed[0]['id']}</info> to queue one again, or <info>queue:retry all</info>.");

        return self::SUCCESS;
    }
}
