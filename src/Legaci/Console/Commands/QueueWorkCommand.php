<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Queue\Worker;

class QueueWorkCommand extends Command
{
    protected string $signature = 'queue:work
        {--queue=default : Queues to work, in priority order, such as high,default}
        {--stop-when-empty : Stop once no job is due}
        {--max-jobs=0 : Stop after this many jobs}
        {--max-time=0 : Stop after this many seconds}
        {--sleep=1 : Seconds to wait when no job is due}
        {--memory=128 : Stop once the worker uses this many MB}';

    protected string $description = 'Run queued jobs until stopped; run it under a process manager that restarts it';

    public function handle(Worker $worker): int
    {
        $queues = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('queue')))));

        $worker->work(
            $queues ?: ['default'],
            fn (string $line) => $this->line($line),
            maxJobs: (int) $this->option('max-jobs'),
            maxTime: (int) $this->option('max-time'),
            stopWhenEmpty: (bool) $this->option('stop-when-empty'),
            sleep: (int) $this->option('sleep'),
            memoryMb: (int) $this->option('memory'),
        );

        return self::SUCCESS;
    }
}
