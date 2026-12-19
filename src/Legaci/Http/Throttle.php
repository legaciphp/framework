<?php

namespace Legaci\Http;

use Closure;
use Legaci\Auth\Auth;
use Legaci\Cache\Cache;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Routing\Route;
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

    /**
     * A route's own bucket: its name, or else its methods and URI, without
     * its API version, so every version of a route shares one count.
     */
    private function bucket(?Route $route): string
    {
        $version = $route?->getVersion();
        $name = $route?->getName();

        if ($name !== null) {
            return $version === null ? $name : substr($name, strlen($version) + 1);
        }

        $uri = $version === null ? (string) $route?->uri : preg_replace('#/'.preg_quote($version, '#').'(?=/|$)#', '', $route->uri, 1);

        return implode('|', $route?->methods ?? []).' '.$uri;
    }

    public function handle(Request $request, Closure $next, string $max, string $seconds, ?string $bucket = null): Response
    {
        [$max, $seconds] = [(int) $max, (int) $seconds];
        $now = time();

        // Windows line up with the clock, so every worker agrees where one ends.
        $window = intdiv($now, $seconds);
        $reset = ($window + 1) * $seconds - $now;
        $route = $request->route();
        $bucket ??= $this->bucket($route);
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
