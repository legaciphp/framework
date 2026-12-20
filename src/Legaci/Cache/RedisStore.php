<?php

namespace Legaci\Cache;

use Legaci\Redis\Redis;

/**
 * Keeps values in Redis, shared by every worker and server, under
 * "cache:" after the Redis prefix. Redis deletes expired values itself.
 * Values are stored serialized, so keep Redis out of reach of anyone you
 * wouldn't let run code.
 */
final class RedisStore implements Store
{
    /** Counts a hit, and starts the window's expiry on its first. */
    private const INCREMENT = <<<'LUA'
        local hits = redis.call('incr', KEYS[1])
        if hits == 1 then redis.call('expire', KEYS[1], ARGV[1]) end
        return hits
        LUA;

    public function __construct(private Redis $redis)
    {
    }

    public function get(string $key): mixed
    {
        $value = $this->redis->client()->get("cache:$key");

        // increment() stores plain integers, which INCR needs; serialized values never are.
        return match (true) {
            ! is_string($value) => null,
            ctype_digit($value) => (int) $value,
            default => unserialize($value),
        };
    }

    public function put(string $key, mixed $value, ?int $seconds): void
    {
        $client = $this->redis->client();

        match (true) {
            $seconds === null => $client->set("cache:$key", serialize($value)),
            $seconds > 0 => $client->setex("cache:$key", $seconds, serialize($value)),
            // Already expired, as the other stores treat it.
            default => $client->del("cache:$key"),
        };
    }

    public function forget(string $key): void
    {
        $this->redis->client()->del("cache:$key");
    }

    public function increment(string $key, int $seconds): int
    {
        return (int) $this->redis->client()->eval(self::INCREMENT, ["cache:$key", max(1, $seconds)], 1);
    }
}
