<?php

namespace Legaci\Http;

use Closure;
use Legaci\Auth\Auth;
use Legaci\Cache\Cache;
use Legaci\Http\Exceptions\HttpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "throttle" and added by #[RateLimit]: counts
 * each caller's requests in fixed windows of $seconds and answers 429 with
 * Retry-After once a caller passes $max. Every response says where the
 * caller stands in RateLimit-Limit, RateLimit-Remaining, and RateLimit-Reset
 * (seconds until the window ends).
 */
class Throttle
{
    public function __construct(protected Cache $cache, protected Auth $auth)
    {
    }

    public function handle(Request $request, Closure $next, string $max, string $seconds, ?string $bucket = null): Response
    {
        [$max, $seconds] = [(int) $max, (int) $seconds];
        $now = time();

        // Windows line up with the clock, so every worker agrees where one ends.
        $window = intdiv($now, $seconds);
        $reset = ($window + 1) * $seconds - $now;
        $route = $request->route();
        $bucket ??= $route?->getName() ?? implode('|', $route?->methods ?? []).' '.$route?->uri;
        $caller = $this->auth->check() ? 'user:'.$this->auth->id() : 'ip:'.$request->getClientIp();

        $hits = $this->cache->increment("legaci:rate:$bucket:$caller:$window", $seconds);
        $headers = ['RateLimit-Limit' => (string) $max, 'RateLimit-Remaining' => (string) max(0, $max - $hits), 'RateLimit-Reset' => (string) $reset];

        if ($hits > $max) {
            throw new HttpException(429, "Too many requests. Try again in $reset seconds.", $headers + ['Retry-After' => (string) $reset]);
        }

        $response = $next($request);
        $response->headers->add($headers);

        return $response;
    }
}
