<?php

namespace Legaci\Http;

use Attribute;
use InvalidArgumentException;

/**
 * Limits how often each caller may use a route, counted in the cache:
 *
 *     #[Post('/auth/login')]
 *     #[RateLimit(5, per: 'minute')]
 *
 * A caller is the signed-in user, or else the client's IP address, so put
 * the route behind "auth" to count users. Routes share a limit when they
 * name the same bucket. In a module's or domain's middleware,
 * "throttle:600,60" (600 per 60 seconds) does the same.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RateLimit
{
    private const UNITS = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400];

    public readonly int $seconds;

    /**
     * @param  int|"second"|"minute"|"hour"|"day"  $per  The window, in seconds or as a unit
     * @param  string|null  $bucket  A name routes share their count under; the route by default
     */
    public function __construct(public int $max, int|string $per = 'minute', public ?string $bucket = null)
    {
        // @phpstan-ignore nullCoalesce.offset (checks callers that pass another unit despite the PHPDoc)
        $this->seconds = is_int($per) ? $per : (self::UNITS[$per] ?? throw new InvalidArgumentException("Rate limit per [$per] must be seconds or one of: ".implode(', ', array_keys(self::UNITS)).'.'));

        if ($max < 1 || $this->seconds < 1) {
            throw new InvalidArgumentException('A rate limit needs at least 1 request per at least 1 second.');
        }
    }

    /**
     * The middleware that enforces it.
     */
    public function middleware(): string
    {
        return Throttle::class.':'.$this->max.','.$this->seconds.($this->bucket === null ? '' : ','.$this->bucket);
    }
}
