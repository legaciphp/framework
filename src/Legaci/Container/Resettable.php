<?php

namespace Legaci\Container;

/**
 * A long-lived service that holds state it must drop between requests, such
 * as a memoised lookup or a buffer. After each request, Legaci calls reset()
 * on every resolved instance that implements this, so in a long-running
 * worker the next request starts clean while the service stays built.
 */
interface Resettable
{
    public function reset(): void;
}
