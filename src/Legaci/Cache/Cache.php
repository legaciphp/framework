<?php

namespace Legaci\Cache;

use Closure;
use Legaci\Tenancy\Tenancy;

/**
 * Keeps values between requests in the store config('cache.store') picks:
 * "database", shared by every worker and server, or "array", in the PHP
 * process only. Type-hint it:
 *
 *     $rates = $cache->remember('exchange-rates', 3600, fn () => $this->bank->rates());
 *
 * Null means missing, so a callback that returns null runs every time.
 *
 * While a tenant is set, keys belong to it: Acme's "dashboard" and Globex's
 * "dashboard" are different entries. shared() gives the cache every tenant
 * sees, for values such as exchange rates.
 */
final class Cache
{
    public function __construct(private Store $store, private ?Tenancy $tenancy = null)
    {
    }

    /**
     * The cache every tenant shares, whatever tenant is set.
     */
    public function shared(): self
    {
        return new self($this->store);
    }

    private function key(string $key): string
    {
        $tenant = $this->tenancy?->id();

        return $tenant === null ? $key : "tenant:$tenant:$key";
    }

    /**
     * @phpstan-impure
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store->get($this->key($key)) ?? $default;
    }

    public function has(string $key): bool
    {
        return $this->store->get($this->key($key)) !== null;
    }

    /**
     * @param  int|null  $seconds  How long to keep it, or null for until it's forgotten
     */
    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->store->put($this->key($key), $value, $seconds);
    }

    public function forget(string $key): void
    {
        $this->store->forget($this->key($key));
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
        $key = $this->key($key);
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
        return $this->store->increment($this->key($key), $seconds);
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
