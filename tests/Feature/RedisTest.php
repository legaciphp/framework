<?php

namespace Tests\Feature;

use Legaci\Cache\Cache;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Queue\Queue;
use Legaci\Queue\Worker;
use Legaci\Redis\Redis;
use PHPUnit\Framework\TestCase;
use Redis as Client;
use RuntimeException;

final class RedisNote
{
    public function __construct(public string $note)
    {
    }

    public function handle(Connection $db): void
    {
        $db->insert('log', ['entry' => $this->note]);
    }
}

final class RedisExplodes
{
    public function handle(): void
    {
        throw new RuntimeException('Boom.');
    }
}

/**
 * The cache and queue on a real Redis. Set LEGACI_TEST_REDIS, such as
 * redis://127.0.0.1:6379/15, to run them; each test uses its own key
 * prefix and deletes its keys afterwards.
 */
class RedisTest extends TestCase
{
    private Application $app;

    private Client $raw;

    private string $prefix;

    protected function setUp(): void
    {
        $url = getenv('LEGACI_TEST_REDIS');

        if (! $url || ! extension_loaded('redis')) {
            $this->markTestSkipped('Set LEGACI_TEST_REDIS and install the redis extension to run the Redis tests.');
        }

        $this->prefix = 'legaci-test-'.bin2hex(random_bytes(4)).':';
        $this->app = new Application(sys_get_temp_dir().'/legaci-redis-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => '/dev/null'],
            'redis' => ['url' => $url, 'prefix' => $this->prefix],
            'cache' => ['store' => 'redis'],
            'queue' => ['connection' => 'redis', 'retry_after' => 60],
        ]);
        $this->app->make(Connection::class)->pdo()->exec('
            create table failed_jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null);
            create table log (entry text not null);
        ');

        // A second client without the prefix, to look at what's stored.
        $this->raw = (new Redis(['url' => $url, 'prefix' => '']))->client();
    }

    protected function tearDown(): void
    {
        if (isset($this->raw)) {
            $keys = $this->raw->keys($this->prefix.'*');
            $keys === [] || $this->raw->del($keys);
        }
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $keys = array_map(fn (string $key) => substr($key, strlen($this->prefix)), $this->raw->keys($this->prefix.'*'));
        sort($keys);

        return $keys;
    }

    public function test_the_cache_stores_values_under_the_prefix_and_lets_redis_expire_them(): void
    {
        $cache = $this->app->make(Cache::class);

        $cache->put('rates', ['eur' => 1.17], 60);
        $cache->put('forever', 'kept');
        $cache->put('stale', 'old', -1);

        $this->assertSame([['eur' => 1.17], 'kept', null], [$cache->get('rates'), $cache->get('forever'), $cache->get('stale')]);
        $this->assertSame(['cache:forever', 'cache:rates'], $this->keys());
        $this->assertSame(-1, $this->raw->ttl($this->prefix.'cache:forever'));
        $this->assertGreaterThan(55, $this->raw->ttl($this->prefix.'cache:rates'));

        $cache->forget('rates');
        $this->assertNull($cache->get('rates'));
    }

    public function test_counters_count_atomically_in_a_window_set_by_the_first_hit(): void
    {
        $cache = $this->app->make(Cache::class);

        $this->assertSame([1, 2, 3], [$cache->increment('hits', 60), $cache->increment('hits', 60), $cache->increment('hits', 60)]);
        $this->assertSame(3, $cache->get('hits'));

        // Later hits don't push the window's end back.
        $this->raw->expire($this->prefix.'cache:hits', 5);
        $cache->increment('hits', 60);
        $this->assertLessThanOrEqual(5, $this->raw->ttl($this->prefix.'cache:hits'));

        // A window that ended starts again at 1, and forget() clears a counter, as the scheduler's locks need.
        $this->raw->del($this->prefix.'cache:hits');
        $this->assertSame(1, $cache->increment('hits', 60));
        $cache->forget('hits');
        $this->assertSame(1, $cache->increment('hits', 60));
    }

    public function test_jobs_are_claimed_once_in_order_and_delayed_jobs_wait(): void
    {
        $queue = $this->app->make(Queue::class);
        $first = (int) $queue->push(new RedisNote('a'));
        $queue->push(new RedisNote('b'));
        $queue->push(new RedisNote('later'), delay: 60);

        $claimed = $queue->reserve('default');
        $this->assertSame([$first, 1, 'a'], [$claimed['id'], $claimed['attempts'], unserialize($claimed['payload'])->note]);
        $this->assertSame('b', unserialize($queue->reserve('default')['payload'])->note, 'A second worker gets the next job.');
        $this->assertNull($queue->reserve('default'), 'The delayed job waits.');
        $this->assertNull($queue->reserve('other'), 'Queues are separate.');

        $queue->release($claimed, 0);
        $again = $queue->reserve('default');
        $this->assertSame([$first, 2], [$again['id'], $again['attempts']]);

        // Once due, the delayed job runs too.
        $this->raw->zAdd($this->prefix.'queues:default:delayed', time() - 1, ...$this->raw->zRange($this->prefix.'queues:default:delayed', 0, -1));
        $this->assertSame('later', unserialize($queue->reserve('default')['payload'])->note);
    }

    public function test_a_job_whose_worker_died_is_claimed_again_after_retry_after(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new RedisNote('a'));
        $claimed = $queue->reserve('default');
        $this->assertNull($queue->reserve('default'));

        $this->raw->zAdd($this->prefix.'queues:default:reserved', time() - 1, $claimed['reserved']);
        $again = $queue->reserve('default');

        $this->assertSame([$claimed['id'], 2], [$again['id'], $again['attempts']]);
    }

    public function test_failed_jobs_move_to_the_database_and_retry_back_to_redis(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new RedisNote('a'));
        $claimed = $queue->reserve('default');

        $queue->fail($claimed, new RuntimeException('Card declined.'));
        $this->assertCount(1, $queue->failed());
        $this->assertSame(['queues:ids'], $this->keys(), 'Nothing of the job is left in Redis.');

        $this->assertSame(1, $queue->retry());
        $this->assertSame([], $queue->failed());
        $this->assertSame('a', unserialize($queue->reserve('default')['payload'])->note);
    }

    public function test_a_job_pushed_in_a_transaction_appears_only_once_it_commits(): void
    {
        $queue = $this->app->make(Queue::class);
        $db = $this->app->make(Connection::class);

        $db->transaction(function () use ($queue, $db) {
            $db->transaction(fn () => $queue->push(new RedisNote('committed')));
            $this->assertNull($queue->reserve('default'), 'Not before the outermost transaction commits.');
        });
        $this->assertSame('committed', unserialize($queue->reserve('default')['payload'])->note);

        try {
            $db->transaction(function () use ($queue) {
                $queue->push(new RedisNote('rolled back'));

                throw new RuntimeException('Rolled back.');
            });
        } catch (RuntimeException) {
        }
        // A later commit mustn't send it either.
        $db->transaction(fn () => null);
        $this->assertNull($queue->reserve('default'));
    }

    public function test_the_worker_runs_redis_jobs_and_fails_the_ones_that_throw(): void
    {
        $queue = $this->app->make(Queue::class);
        $queue->push(new RedisNote('first'));
        $queue->push(new RedisExplodes());
        $queue->push(new RedisNote('second'));

        $lines = [];
        $ran = $this->app->make(Worker::class)->work(['default'], function (string $line) use (&$lines) {
            $lines[] = $line;
        }, stopWhenEmpty: true);

        $this->assertSame(3, $ran);
        $this->assertSame(['first', 'second'], array_column($this->app->make(Connection::class)->select('select entry from log'), 'entry'));
        $this->assertStringContainsString('Failed Tests\Feature\RedisExplodes', $lines[1]);
        $this->assertCount(1, $queue->failed());
        $this->assertSame(['queues:ids'], $this->keys());
    }
}
