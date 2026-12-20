<?php

namespace Legaci\Cache;

use Closure;

/**
 * Keeps values between requests in the store config('cache.store') picks:
 * "database", shared by every worker and server, or "array", in the PHP
 * process only. Type-hint it:
 *
 *     $rates = $cache->remember('exchange-rates', 3600, fn () => $this->bank->rates());
 *
 * Null means missing, so a callback that returns null runs every time.
 */
final class Cache
{
    public function __construct(private Store $store)
    {
    }

    /**
     * @phpstan-impure
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store->get($key) ?? $default;
    }

    public function has(string $key): bool
    {
        return $this->store->get($key) !== null;
    }

    /**
     * @param  int|null  $seconds  How long to keep it, or null for until it's forgotten
     */
    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->store->put($key, $value, $seconds);
    }

    public function forget(string $key): void
    {
        $this->store->forget($key);
    }

    /**
     * The cached value, or $callback's result, kept for $seconds.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, ?int $seconds, Closure $callback): mixed
    {
        $value = $this->store->get($key);

        if ($value === null) {
            $this->store->put($key, $value = $callback(), $seconds);
        }

        return $value;
    }

    /**
     * Count a hit in a window of $seconds that starts with the first hit,
     * atomically across workers, and return the count so far.
     */
    public function increment(string $key, int $seconds): int
    {
        return $this->store->increment($key, $seconds);
    }

    /**
     * Delete expired entries, for stores that keep them until then, and
     * return how many went. The scheduler does this every hour.
     */
    public function prune(): int
    {
        return method_exists($this->store, 'prune') ? $this->store->prune() : 0;
    }
}
