<?php

namespace Legaci\Testing;

use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For PHPUnit tests: checks that one request leaves nothing behind that
 * changes the next, as a long-running worker needs.
 *
 *     public function test_users_do_not_see_each_other(): void
 *     {
 *         $this->assertRequestsAreIsolated(
 *             $this->request('/me', ['Authorization' => 'Bearer ada-token']),
 *             $this->request('/me', ['Authorization' => 'Bearer grace-token']),
 *         );
 *     }
 *
 * Use endpoints whose responses are deterministic: a timestamp or random ID
 * in the body makes every comparison fail.
 */
trait ChecksWorkerIsolation
{
    /**
     * A freshly configured application, such as require base_path('bootstrap/app.php').
     */
    abstract protected function createApplication(): Application;

    /**
     * Send $second to a fresh app, then send $first and $second through one
     * shared app, and fail if $second's two responses differ.
     */
    protected function assertRequestsAreIsolated(Request $first, Request $second): void
    {
        $alone = $this->describeResponse($this->createApplication()->make(Kernel::class)->handle($second->duplicate()));

        $kernel = $this->createApplication()->make(Kernel::class);
        $kernel->handle($first->duplicate());
        $afterFirst = $this->describeResponse($kernel->handle($second->duplicate()));

        $this->assertSame(
            $alone,
            $afterFirst,
            sprintf(
                'The request to [%s] answered differently after a request to [%s] on the same app, so that request leaked state. Look for singletons, static properties, or static variables that hold per-request data.',
                $second->getPathInfo(),
                $first->getPathInfo(),
            ),
        );
    }

    protected function request(string $uri, array $headers = [], string $method = 'GET', ?array $json = null): Request
    {
        $request = Request::create($uri, $method, server: $json === null ? [] : ['CONTENT_TYPE' => 'application/json'], content: $json === null ? null : json_encode($json));
        $request->headers->add($headers);

        return $request;
    }

    /**
     * The parts of a response a client relies on. The Date header changes
     * with the clock, so it's left out.
     */
    private function describeResponse(Response $response): array
    {
        $headers = $response->headers->all();
        unset($headers['date']);

        return ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => $response->getContent()];
    }
}
