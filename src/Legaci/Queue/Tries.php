<?php

namespace Legaci\Queue;

use Attribute;

/**
 * How many times a job may run before it fails for good, and how long to
 * wait before each retry: #[Tries(3, backoff: [10, 60])] waits 10 seconds
 * after the first failure and 60 after the second. A single number waits
 * the same each time. Without it, a job runs once.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Tries
{
    /**
     * @param  int|list<int>  $backoff  Seconds to wait before each retry
     */
    public function __construct(public int $times, public int|array $backoff = 0)
    {
    }

    /**
     * Seconds to wait after the $attempt-th run failed; a list's last value
     * repeats.
     */
    public function backoff(int $attempt): int
    {
        if (is_int($this->backoff)) {
            return $this->backoff;
        }

        return $this->backoff === [] ? 0 : $this->backoff[min($attempt, count($this->backoff)) - 1];
    }
}
