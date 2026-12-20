<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Queue\Queue;
use Legaci\Queue\Traced;
use Legaci\Queue\Tries;
use Legaci\Queue\Worker;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordNote
{
    public function __construct(public string $note)
    {
    }

    public function handle(Connection $db, Auth $auth): void
    {
        // Whoever a previous job signed in must be gone by now.
        $db->insert('log', ['entry' => $this->note.($auth->check() ? ' as '.$auth->id() : '')]);
        $auth->login(7);
    }
}

#[Tries(3, backoff: [5, 30])]
final class ChargeCard
{
    public function handle(Connection $db): void
    {
        $db->insert('log', ['entry' => 'charge']);

        throw new RuntimeException('Card declined.');
    }

    public function failed(\Throwable $e): void
    {
        app(Connection::class)->insert('log', ['entry' => 'gave up: '.$e->getMessage()]);
    }
}

final class Explodes
{
    public function handle(): void
    {
        throw new RuntimeException('Boom.');
    }
}

class QueueTest extends TestCase
{
    private Application $app;

    private Connection $db;

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir().'/legaci-queue-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => '/dev/null'],
            'queue' => ['connection' => 'database', 'retry_after' => 60],
        ]);
        $this->db = $this->app->make(Connection::class);
        $this->db->pdo()->exec('
            create table jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, attempts integer not null default 0, available_at integer not null, reserved_at integer, created_at integer not null);
            create table failed_jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null);
            create table log (entry text not null);
        ');
    }

    private function work(string ...$queues): array
    {
        $lines = [];
        $this->app->make(Worker::class)->work($queues ?: ['default'], function (string $line) use (&$lines) {
            $lines[] = $line;
        }, stopWhenEmpty: true);

        return $lines;
    }

    private function log(): array
    {
        return array_column($this->db->select('select entry from log'), 'entry');
    }

    public function test_jobs_run_once_in_order_with_higher_queues_first_and_none_leaks_into_the_next(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new RecordNote('low'), queue: 'low');
        $queue->push(new RecordNote('first'));
        $queue->push(new RecordNote('later'), delay: 60);
        $queue->push(new RecordNote('second'));

        $lines = $this->work('default', 'low');

        $this->assertSame(['first', 'second', 'low'], $this->log(), 'A job signed in user 7; the next job starts signed out.');
        $this->assertMatchesRegularExpression('/^Processed Tests\\\\Feature\\\\RecordNote \(#2\) in [\d.]+ ms$/', $lines[0]);
        $this->assertSame([], $this->work('default', 'low'), 'A delayed job waits.');

        $this->db->execute('update jobs set available_at = ?', [time()]);
        $this->assertCount(1, $this->work());
        $this->assertSame(0, $this->db->scalar('select count(*) from jobs'));
    }

    public function test_a_job_queued_with_tracing_on_runs_and_lists_by_its_own_class_with_tracing_off(): void
    {
        $traceparent = ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'];
        $this->db->insert('jobs', ['queue' => 'default', 'payload' => serialize(new Traced(new RecordNote('traced'), $traceparent)), 'attempts' => 0, 'available_at' => 0, 'created_at' => time()]);
        $this->db->insert('jobs', ['queue' => 'default', 'payload' => serialize(new Traced(new Explodes(), $traceparent)), 'attempts' => 0, 'available_at' => 0, 'created_at' => time()]);

        $this->assertSame(['Processed Tests\Feature\RecordNote (#1)', 'Failed Tests\Feature\Explodes (#2): Boom.'], array_map(fn (string $line) => preg_replace('/ in [\d.]+ ms$/', '', $line), $this->work()));
        $this->assertSame(['traced'], $this->log());

        $console = $this->app->make(ConsoleKernel::class);
        $console->call('queue:failed');
        $this->assertMatchesRegularExpression('/1 +default +Tests\\\\Feature\\\\Explodes /', $console->output());
    }

    public function test_a_failing_job_is_retried_after_its_backoff_then_kept_as_failed_and_retried_by_command(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new ChargeCard());
        $due = fn () => (int) $this->db->scalar('select available_at from jobs') - time();

        $this->assertSame(['Retrying Tests\Feature\ChargeCard (#1) in 5s after try 1 of 3: Card declined.'], $this->work());
        $this->assertEqualsWithDelta(5, $due(), 1);
        $this->db->execute('update jobs set available_at = 0');
        $this->work();
        $this->assertEqualsWithDelta(30, $due(), 1);
        $this->db->execute('update jobs set available_at = 0');

        $this->assertSame(['Failed Tests\Feature\ChargeCard (#1): Card declined.'], $this->work());
        $this->assertSame(['charge', 'charge', 'charge', 'gave up: Card declined.'], $this->log());
        $this->assertSame(0, $this->db->scalar('select count(*) from jobs'));

        // A job without #[Tries] runs once.
        $queue->push(new Explodes());
        $this->assertSame(['Failed Tests\Feature\Explodes (#2): Boom.'], $this->work());

        $console = $this->app->make(ConsoleKernel::class);
        $console->call('queue:failed');
        $this->assertMatchesRegularExpression('/1 +default +Tests\\\\Feature\\\\ChargeCard .*RuntimeException: Card declined\./', $console->output());

        $this->assertSame(0, $console->call('queue:retry', ['ids' => ['2']]));
        $this->assertSame([['Tests\Feature\ChargeCard']], array_map(fn ($row) => [unserialize($row['payload'])::class], $queue->failed()));
        $this->assertSame(['Failed Tests\Feature\Explodes (#3): Boom.'], $this->work(), 'Retried, it runs again with fresh tries.');
        $console->call('queue:retry', ['ids' => ['all']]);
        $this->assertSame(2, $this->db->scalar('select count(*) from jobs'));
        $this->assertSame([], $queue->failed());
    }

    public function test_a_claimed_job_belongs_to_one_worker_until_it_outlives_retry_after(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new ChargeCard());
        $queue->push(new RecordNote('only'));

        $first = $queue->reserve('default');
        $this->assertSame([1, 1], [$first['id'], $first['attempts']]);
        $this->assertSame(2, $queue->reserve('default')['id'], 'A second worker gets the next job, not the claimed one.');
        $this->assertNull($queue->reserve('default'));

        // Its worker died: after retry_after, another worker claims it again.
        $this->db->execute('update jobs set reserved_at = ? where id = 1', [time() - 61]);
        $this->assertSame([1, 2], [($again = $queue->reserve('default'))['id'], $again['attempts']]);

        // Claimed more times than it may run: it fails without running.
        $this->db->execute('update jobs set reserved_at = 0, attempts = 3 where id = 1');
        $this->assertSame(['Failed Tests\Feature\ChargeCard (#1): Tests\Feature\ChargeCard (#1) was claimed again after its last try, so it stopped or outlived queue.retry_after; it won\'t run again.'], array_slice($this->work(), 0, 1));
        $this->assertSame(['gave up: Tests\Feature\ChargeCard (#1) was claimed again after its last try, so it stopped or outlived queue.retry_after; it won\'t run again.'], $this->log());
    }

    public function test_a_job_whose_class_is_gone_fails_and_sync_runs_jobs_at_once(): void
    {
        $this->db->insert('jobs', ['queue' => 'default', 'payload' => 'O:12:"App\Jobs\Old":0:{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
        $this->assertSame(['Failed job #1: Job #1 can\'t be unserialized; was its class renamed or removed?'], $this->work());

        config(['queue.connection' => 'sync']);
        $this->app->forgetInstance(Queue::class);
        $this->assertNull($this->app->make(Queue::class)->push(new RecordNote('now')));
        $this->assertSame(['now'], $this->log());
        $this->assertSame(0, $this->db->scalar('select count(*) from jobs'));

        $this->expectExceptionMessage('stdClass needs a handle() method to be queued.');
        $this->app->make(Queue::class)->push(new \stdClass());
    }
}
