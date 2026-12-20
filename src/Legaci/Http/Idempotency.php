<?php

namespace Legaci\Http;

use Closure;
use Legaci\Auth\Auth;
use Legaci\Cache\Cache;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "idempotent" and added by #[Idempotent]. The
 * first request with an Idempotency-Key runs, and its response is kept in
 * the cache for $seconds; a retry with the same key gets that response
 * again, marked Idempotent-Replayed. Keys belong to the caller who sent
 * them. Reusing a key for a different request answers 422, and a retry
 * that arrives while the first request still runs answers 409. Errors
 * thrown and 5xx responses aren't kept, so the client can retry them.
 */
class Idempotency
{
    public const HEADER = 'Idempotency-Key';

    /** How long a request may hold its key before a retry may run again. */
    private const LOCK_SECONDS = 300;

    public function __construct(protected Cache $cache, protected Auth $auth)
    {
    }

    public function handle(Request $request, Closure $next, string $seconds, ?string $required = null): Response
    {
        $key = $request->headers->get(self::HEADER);

        if ($request->isMethodSafe() || ($key === null && $required === null)) {
            return $next($request);
        }

        if ($key === null || $key === '' || strlen($key) > 255) {
            throw new ValidationException([self::HEADER => [$key === null
                ? 'Send an Idempotency-Key header, such as a new UUID, with this request.'
                : 'The Idempotency-Key header must be 1 to 255 characters.']]);
        }

        $caller = $this->auth->check() ? 'user:'.$this->auth->id() : 'ip:'.$request->getClientIp();
        $entry = 'legaci:idempotency:'.hash('xxh128', $caller."\n".$key);
        $fingerprint = hash('xxh128', implode("\n", [
            $request->getMethod(), $request->getPathInfo(), $request->getQueryString(), $request->getContent(), serialize($request->request->all()),
        ]));

        if (($stored = $this->cache->get($entry)) !== null) {
            return $this->replay($stored, $fingerprint);
        }

        if ($this->cache->increment("$entry:lock", self::LOCK_SECONDS) > 1) {
            throw new HttpException(409, 'A request with this Idempotency-Key is still running; retry once it finishes.');
        }

        try {
            // It may have finished between the first look and taking the lock.
            if (($stored = $this->cache->get($entry)) !== null) {
                return $this->replay($stored, $fingerprint);
            }

            $response = $next($request);
            $content = $response->getContent();

            if ($response->getStatusCode() < 500 && is_string($content)) {
                $headers = $response->headers->all();
                unset($headers['date']);
                $this->cache->put($entry, ['fingerprint' => $fingerprint, 'status' => $response->getStatusCode(), 'headers' => $headers, 'content' => $content], (int) $seconds);
            }

            return $response;
        } finally {
            $this->cache->forget("$entry:lock");
        }
    }

    private function replay(array $stored, string $fingerprint): Response
    {
        if ($stored['fingerprint'] !== $fingerprint) {
            throw new ValidationException([self::HEADER => ['This Idempotency-Key was already used for a different request; send a new key.']]);
        }

        $response = new Response($stored['content'], $stored['status'], $stored['headers']);
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }
}
