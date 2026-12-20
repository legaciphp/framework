<?php

namespace Legaci\Console\Commands;

use DateTimeImmutable;
use Legaci\Console\Command;
use Legaci\Schedule\Schedule;

class ScheduleListCommand extends Command
{
    protected string $signature = 'schedule:list';

    protected string $description = 'List the scheduled tasks and when each runs next';

    public function handle(Schedule $schedule): int
    {
        $now = new DateTimeImmutable();
        $rows = [];

        foreach ($schedule->tasks() as $class => $cron) {
            $rows[] = [$class.($schedule->runsForEachTenant($class) ? ' (each tenant)' : ''), $cron->expression, $cron->next($now)->format('Y-m-d H:i T')];
        }

        $this->table(['Task', 'Cron', 'Next run'], $rows);

        return self::SUCCESS;
    }
}
