<?php

namespace Legaci\Queue;

use Legaci\Database\Connection;
use Legaci\Redis\Redis;

/**
 * Keeps jobs in Redis, under "queues:<name>" after the Redis prefix: a list
 * of due jobs, a sorted set of delayed ones by when they're due, and a
 * sorted set of claimed ones by when their claim runs out. Each job is
 * stored as "<id>:<payload>", with its attempts in a hash beside them.
 *
 * A job pushed inside a database transaction reaches Redis only once the
 * transaction commits, as with the database driver, so a worker never
 * runs it before its rows exist, or after a rollback.
 */
final class RedisDriver implements Driver
{
    /** How many delayed or abandoned jobs one claim moves back, at most. */
    private const MIGRATE_LIMIT = 100;

    private const PUSH = <<<'LUA'
        -- KEYS: due list, delayed set. ARGV: job, due at, now.
        if tonumber(ARGV[2]) <= tonumber(ARGV[3]) then
            redis.call('rpush', KEYS[1], ARGV[1])
        else
            redis.call('zadd', KEYS[2], ARGV[2], ARGV[1])
        end
        return 1
        LUA;

    private const RESERVE = <<<'LUA'
        -- KEYS: due list, delayed set, claimed set, attempts hash.
        -- ARGV: now, claim expiry, how many to move back at most.
        for _, set in ipairs({KEYS[2], KEYS[3]}) do
            local due = redis.call('zrangebyscore', set, '-inf', ARGV[1], 'LIMIT', 0, tonumber(ARGV[3]))
            for _, job in ipairs(due) do
                redis.call('zrem', set, job)
                redis.call('rpush', KEYS[1], job)
            end
        end

        local job = redis.call('lpop', KEYS[1])
        if not job then return false end

        redis.call('zadd', KEYS[3], ARGV[2], job)
        local attempts = redis.call('hincrby', KEYS[4], string.match(job, '^(%d+):'), 1)
        return {job, attempts}
        LUA;

    private const RELEASE = <<<'LUA'
        -- KEYS: claimed set, delayed set. ARGV: job, due at.
        if redis.call('zrem', KEYS[1], ARGV[1]) == 1 then
            redis.call('zadd', KEYS[2], ARGV[2], ARGV[1])
        end
        return 1
        LUA;

    public function __construct(private Redis $redis, private Connection $db)
    {
    }

    public function push(string $queue, string $payload, int $availableAt): int
    {
        $client = $this->redis->client();
        $id = (int) $client->incr('queues:ids');

        $this->db->afterCommit(fn () => $this->redis->client()->eval(
            self::PUSH,
            [...$this->keys($queue, 'due', 'delayed'), "$id:$payload", $availableAt, time()],
            2,
        ));

        return $id;
    }

    public function reserve(string $queue, int $retryAfter): ?array
    {
        $now = time();
        $claimed = $this->redis->client()->eval(
            self::RESERVE,
            [...$this->keys($queue, 'due', 'delayed', 'reserved', 'attempts'), $now, $now + $retryAfter, self::MIGRATE_LIMIT],
            4,
        );

        if (! is_array($claimed)) {
            return null;
        }

        [$member, $attempts] = $claimed;
        [$id, $payload] = explode(':', (string) $member, 2);

        return ['id' => (int) $id, 'queue' => $queue, 'payload' => $payload, 'attempts' => (int) $attempts, 'reserved' => (string) $member];
    }

    public function delete(array $job): void
    {
        [$reserved, $attempts] = $this->keys($job['queue'], 'reserved', 'attempts');

        $this->redis->client()->multi()
            ->zRem($reserved, $this->member($job))
            ->hDel($attempts, (string) $job['id'])
            ->exec();
    }

    public function release(array $job, int $availableAt): void
    {
        $this->redis->client()->eval(self::RELEASE, [...$this->keys($job['queue'], 'reserved', 'delayed'), $this->member($job), $availableAt], 2);
    }

    /**
     * @return list<string>
     */
    private function keys(string $queue, string ...$parts): array
    {
        return array_values(array_map(fn (string $part) => $part === 'due' ? "queues:$queue" : "queues:$queue:$part", $parts));
    }

    /**
     * @param  array{id: int, payload: string, reserved?: string}  $job
     */
    private function member(array $job): string
    {
        return $job['reserved'] ?? "{$job['id']}:{$job['payload']}";
    }
}
