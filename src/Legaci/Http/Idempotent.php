<?php

namespace Legaci\Http;

use Attribute;
use InvalidArgumentException;

/**
 * Lets a client retry a write without doing it twice. The client sends an
 * Idempotency-Key header, and a retry with the same key gets the first
 * response back instead of running the action again:
 *
 *     #[Post('/payments', name: 'payments.store')]
 *     #[Idempotent]
 *
 * Responses are kept for $hours. With $required, a request without a key
 * is rejected. In a module's or domain's middleware, "idempotent:86400"
 * (seconds) does the same.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Idempotent
{
    public function __construct(public int $hours = 24, public bool $required = false)
    {
        if ($hours < 1) {
            throw new InvalidArgumentException('Idempotent responses must be kept for at least 1 hour.');
        }
    }

    /**
     * The middleware that enforces it.
     */
    public function middleware(): string
    {
        return Idempotency::class.':'.($this->hours * 3600).($this->required ? ',required' : '');
    }
}
