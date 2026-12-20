<?php

namespace Legaci\Health;

use Closure;
use Legaci\Cache\Cache;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Database\Connection;
use Legaci\Redis\Redis;
use RuntimeException;
use Throwable;

/**
 * The checks the readiness route runs: whether this worker can reach what
 * it needs to serve requests. Legaci checks the database and the cache
 * store, and Redis when the queue uses it. Add your own in a service
 * provider's boot(), such as a payment provider your API can't work
 * without:
 *
 *     $health->check('payments', fn (Payments $payments) => $payments->ping());
 *
 * A check fails by throwing or returning false. Its dependencies are
 * injected, as in an action.
 */
final class Health
{
    /** @var array<string, Closure>|null Legaci's checks, decided once config has loaded */
    private ?array $checks = null;

    public function __construct(private Application $app)
    {
    }

    /**
     * @return array<string, Closure>
     */
    private function checks(): array
    {
        if ($this->checks !== null) {
            return $this->checks;
        }

        $checks = [
            'database' => fn (Connection $db) => $db->scalar('select 1'),
            'cache' => function (Cache $cache) {
                $key = 'legaci:health:'.bin2hex(random_bytes(8));
                $cache->put($key, true, 10);

                try {
                    return $cache->get($key) === true;
                } finally {
                    $cache->forget($key);
                }
            },
        ];

        if ($this->app->make('config')->get('queue.connection') === 'redis') {
            $checks['queue'] = fn (Redis $redis) => $redis->client()->ping();
        }

        return $this->checks = $checks;
    }

    /**
     * Add a check, or replace one by its name.
     */
    public function check(string $name, Closure $check): void
    {
        $this->checks();
        $this->checks[$name] = $check;
    }

    /**
     * Remove a check, such as the database check in an API with no database.
     */
    public function forget(string $name): void
    {
        $this->checks();
        unset($this->checks[$name]);
    }

    /**
     * Run every check, and log why each failing one failed.
     *
     * @return array<string, bool> Whether each check passed, by name
     */
    public function run(): array
    {
        $results = [];

        foreach ($this->checks() as $name => $check) {
            try {
                if ($this->app->call($check) === false) {
                    throw new RuntimeException('It returned false.');
                }

                $results[$name] = true;
            } catch (Throwable $e) {
                $this->app->make(Handler::class)->report(new RuntimeException("Health check [$name] failed: {$e->getMessage()}", previous: $e));
                $results[$name] = false;
            }
        }

        return $results;
    }
}
