<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Cache\Cache;
use Legaci\Cache\DatabaseStore;
use Legaci\Cache\PruneCache;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Schedule\Schedule;
use Legaci\Schedule\Scheduled;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Scheduled(every: 'day', at: '03:00')]
final class NightlyReport
{
    /** @var list<string> */
    public static array $runs = [];

    public static ?\Closure $during = null;

    public function __invoke(Connection $db): void
    {
        self::$runs[] = 'nightly';

        if (self::$during !== null) {
            (self::$during)();
        }
    }
}

#[Scheduled(cron: '*/15 10-11 * * *')]
final class QuarterHourly
{
    public function __invoke(): void
    {
        NightlyReport::$runs[] = 'quarter';

        throw new RuntimeException('The report service is down.');
    }
}

#[Scheduled(every: 'minute')]
final class EveryMinute
{
    public function __invoke(): void
    {
        NightlyReport::$runs[] = 'minute';
    }
}

class ScheduleTest extends TestCase
{
    private Application $app;

    private Connection $db;

    protected function setUp(): void
    {
        [NightlyReport::$runs, NightlyReport::$during] = [[], null];
        $this->app = new Application(sys_get_temp_dir().'/legaci-schedule-test');
        config(['database' => ['driver' => 'sqlite', 'database' => ':memory:'], 'logging' => ['path' => '/dev/null']]);
        $this->db = $this->app->make(Connection::class);
        $this->db->execute('create table cache_entries (name varchar(255) primary key, value text not null, expires_at integer)');
        // A shared cache, as every server running the schedule would have.
        $this->app->instance(Cache::class, new Cache(new DatabaseStore($this->db)));

        $schedule = $this->app->make(Schedule::class);
        foreach ([NightlyReport::class, QuarterHourly::class, EveryMinute::class] as $task) {
            $schedule->add($task);
        }
    }

    private function runAt(string $time, ?Application $app = null): array
    {
        $lines = [];
        $failed = ($app ?? $this->app)->make(Schedule::class)->run(new DateTimeImmutable($time), function (string $line) use (&$lines) {
            $lines[] = $line;
        });

        return [$failed, $lines];
    }

    public function test_only_due_tasks_run_and_a_failure_doesnt_stop_the_rest(): void
    {
        [$failed, $lines] = $this->runAt('2026-12-21 03:00');
        $this->assertSame(['nightly', 'minute'], NightlyReport::$runs);
        $this->assertSame(0, $failed);

        NightlyReport::$runs = [];
        [$failed, $lines] = $this->runAt('2026-12-21 10:45');
        $this->assertSame(['quarter', 'minute'], NightlyReport::$runs);
        $this->assertSame(1, $failed);
        $this->assertStringContainsString('Failed Tests\Feature\QuarterHourly: The report service is down.', implode("\n", $lines));
    }

    public function test_a_minute_runs_once_however_many_servers_run_the_schedule(): void
    {
        $this->runAt('2026-12-21 03:00');
        $this->runAt('2026-12-21 03:00');
        $this->assertSame(['nightly', 'minute'], NightlyReport::$runs);

        $this->runAt('2026-12-21 03:01');
        $this->assertSame(['nightly', 'minute', 'minute'], NightlyReport::$runs);
    }

    public function test_a_task_still_running_is_skipped_rather_than_run_twice(): void
    {
        $inner = [];
        NightlyReport::$during = function () use (&$inner) {
            NightlyReport::$during = null;
            // The next day's run starts on another server while this one is still going.
            [, $inner] = $this->runAt('2026-12-22 03:00');
        };

        $this->runAt('2026-12-21 03:00');

        // The outer nightly run, the other server's every-minute task, then the outer one's.
        $this->assertSame(['nightly', 'minute', 'minute'], NightlyReport::$runs);
        $this->assertContains('Skipped Tests\Feature\NightlyReport: its previous run hasn\'t finished.', $inner);

        // Once it finishes, the next run goes ahead.
        NightlyReport::$runs = [];
        $this->runAt('2026-12-23 03:00');
        $this->assertSame(['nightly', 'minute'], NightlyReport::$runs);
    }

    public function test_schedule_commands_run_and_list_tasks_including_the_cache_prune(): void
    {
        $console = $this->app->make(ConsoleKernel::class);

        $this->assertSame(0, $console->call('schedule:list'));
        $this->assertStringContainsString('Tests\Feature\NightlyReport', $console->output());
        $this->assertStringContainsString('0 3 * * *', $console->output());
        $this->assertStringContainsString(PruneCache::class, $console->output());

        $this->assertSame(0, $console->call('schedule:run'));
        $this->assertStringContainsString('Ran Tests\Feature\EveryMinute', $console->output());
    }

    public function test_pruning_deletes_only_expired_cache_entries(): void
    {
        $cache = $this->app->make(Cache::class);
        $cache->put('fresh', 1, 3600);
        $cache->put('forever', 2);
        $this->db->insert('cache_entries', ['name' => 'stale', 'value' => serialize(3), 'expires_at' => time() - 1]);

        $this->assertSame(1, $cache->prune());
        $this->assertSame(['forever', 'fresh'], array_column($this->db->select('select name from cache_entries order by name'), 'name'));
    }
}
