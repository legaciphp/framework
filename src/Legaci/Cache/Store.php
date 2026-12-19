<?php

namespace Legaci\Cache;

/**
 * Where the cache keeps its values. Values are any serializable PHP value
 * except null, which reads as missing.
 */
interface Store
{
    public function get(string $key): mixed;

    /**
     * @param  int|null  $seconds  How long to keep it, or null for until it's forgotten
     */
    public function put(string $key, mixed $value, ?int $seconds): void;

    public function forget(string $key): void;

    /**
     * Add one to a counter and return its new value, atomically, so
     * concurrent workers never lose a hit. The counter starts at 1 and
     * expires $seconds after its first hit, then starts again.
     */
    public function increment(string $key, int $seconds): int;
}
