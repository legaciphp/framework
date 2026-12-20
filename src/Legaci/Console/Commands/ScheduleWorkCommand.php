<?php

namespace Legaci\Console\Commands;

use DateTimeImmutable;
use Legaci\Console\Command;
use Legaci\Schedule\Schedule;
use Legaci\Telemetry\Telemetry;

class ScheduleWorkCommand extends Command
{
    protected string $signature = 'schedule:work';

    protected string $description = 'Run scheduled tasks every minute until stopped, where cron is not available';

    private bool $stopping = false;

    public function handle(Schedule $schedule): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }

        $this->line('Running scheduled tasks every minute. Press Ctrl+C to stop.');

        while (! $this->stopping()) {
            // Wake at the start of each minute, checking for a stop signal every second.
            for ($wait = 60 - (int) date('s'); $wait > 0 && ! $this->stopping(); $wait--) {
                sleep(1);
            }

            if (! $this->stopping()) {
                $schedule->run(new DateTimeImmutable(), fn (string $line) => $this->line($line));
                // This process rarely ends, which is when PHP's SDK would export metrics.
                app(Telemetry::class)->flushMetricsIfDue();
            }
        }

        return self::SUCCESS;
    }

    /**
     * Whether SIGTERM or SIGINT arrived, which can happen during any sleep.
     *
     * @phpstan-impure
     */
    private function stopping(): bool
    {
        return $this->stopping;
    }
}
