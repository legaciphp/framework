<?php

namespace Legaci\Queue;

/**
 * A job queued while tracing was on, stored with the trace context of the
 * span that queued it, so the span that runs it can link back. Jobs queued
 * with tracing off are stored bare, and workers read both.
 *
 * @internal
 */
final class Traced
{
    /**
     * @param  array<string, string>  $context  Trace context headers, such as traceparent
     */
    public function __construct(public readonly object $job, public readonly array $context)
    {
    }
}
