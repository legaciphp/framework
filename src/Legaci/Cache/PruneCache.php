<?php

namespace Legaci\Cache;

use Legaci\Schedule\Scheduled;

/**
 * Deletes expired cache entries every hour. Rate limit counters and
 * idempotency keys expire but stay in the database store's table until
 * something removes them.
 */
#[Scheduled(every: 'hour', at: ':17')]
final class PruneCache
{
    public function __invoke(Cache $cache): void
    {
        $cache->prune();
    }
}
