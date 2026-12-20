<?php

namespace Legaci\Console\Commands;

use DateTimeImmutable;
use Legaci\Console\Command;
use Legaci\Schedule\Schedule;

class ScheduleRunCommand extends Command
{
    protected string $signature = 'schedule:run';

    protected string $description = 'Run the scheduled tasks that are due; have cron run it every minute';

    public function handle(Schedule $schedule): int
    {
        return $schedule->run(new DateTimeImmutable(), fn (string $line) => $this->line($line)) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
