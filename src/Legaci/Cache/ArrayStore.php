<?php

namespace Legaci\Cache;

/**
 * Keeps values in the PHP process. A long-running worker keeps them across
 * requests, but each worker has its own, and PHP-FPM forgets them after
 * every request, so use it for tests and for values every worker can rebuild.
 */
final class ArrayStore implements Store
{
    /** @var array<string, array{mixed, ?int}> Values with their expiry times */
    private array $values = [];

    public function get(string $key): mixed
    {
        [$value, $expires] = $this->values[$key] ?? [null, null];

        if ($expires !== null && $expires <= time()) {
            unset($this->values[$key]);

            return null;
        }

        return $value;
    }

    public function put(string $key, mixed $value, ?int $seconds): void
    {
        $this->values[$key] = [$value, $seconds === null ? null : time() + $seconds];
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }

    public function increment(string $key, int $seconds): int
    {
        $count = $this->get($key);

        if ($count === null) {
            $this->put($key, 1, $seconds);

            return 1;
        }

        $this->values[$key][0] = $count + 1;

        return $count + 1;
    }
}
