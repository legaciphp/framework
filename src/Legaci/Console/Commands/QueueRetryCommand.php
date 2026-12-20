<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Queue\Queue;

class QueueRetryCommand extends Command
{
    protected string $signature = 'queue:retry {ids* : Failed job IDs from queue:failed, or "all"}';

    protected string $description = 'Queue failed jobs again';

    public function handle(Queue $queue): int
    {
        $ids = (array) $this->argument('ids');
        $count = $queue->retry($ids === ['all'] ? [] : array_values(array_map('intval', $ids)));

        $this->info(sprintf('Queued %d failed job%s again.', $count, $count === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
