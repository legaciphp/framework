<?php

namespace Legaci\Testing;

use Legaci\Auth\Jwt;
use Legaci\Auth\Tokens;
use Legaci\Auth\TokenVerifier;
use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\OpenApi\Generator;
use LogicException;

/**
 * For PHPUnit tests: sends JSON requests through the app's HTTP kernel and
 * returns responses with assertions.
 *
 *     public function test_owners_can_delete_users(): void
 *     {
 *         $this->actingAs(1)->delete('/users/2')->assertNoContent();
 *         $this->get('/users', ['page' => 2])->assertOk()->assertJsonPath('meta.current_page', 2);
 *     }
 *
 * Every request in a test goes to the same app, which forgets each
 * request's state afterwards, as a long-running worker does.
 */
trait MakesRequests
{
    private ?Application $application = null;

    /** @var array<string, string> */
    private array $defaultHeaders = [];

    /**
     * A freshly configured application, such as require base_path('bootstrap/app.php').
     */
    abstract protected function createApplication(): Application;

    /**
     * The app this test's requests go to, created on first use: use it to
     * run migrations or seed rows before sending requests.
     */
    protected function app(): Application
    {
        return $this->application ??= $this->createApplication();
    }

    /**
     * Send these headers with every later request in this test.
     *
     * @param  array<string, string>  $headers
     */
    protected function withHeaders(array $headers): static
    {
        $this->defaultHeaders = [...$this->defaultHeaders, ...$headers];

        return $this;
    }

    protected function withToken(string $token): static
    {
        return $this->withHeaders(['Authorization' => "Bearer $token"]);
    }

    /**
     * Sign in as a user for every later request in this test, with a real
     * token from the app's database tokens or JWTs, so requests pass through
     * the same auth middleware as in production. Claims apply to JWTs.
     *
     * @param  array<string, mixed>  $claims
     */
    protected function actingAs(int|string $userId, array $claims = []): static
    {
        $tokens = $this->app()->make(TokenVerifier::class);

        return $this->withToken(match (true) {
            $tokens instanceof Tokens && $claims !== [] => throw new LogicException('Only JWTs carry claims, and this app uses database tokens. Set config(\'auth.tokens\') to "jwt" first.'),
            $tokens instanceof Tokens => $tokens->issue($userId, 'test'),
            $tokens instanceof Jwt => $tokens->issue($userId, $claims),
            default => throw new LogicException('actingAs() issues database tokens or JWTs. For a custom TokenVerifier, pass a token it accepts to withToken().'),
        });
    }

    /**
     * @param  array<string, mixed>  $query  Added to the query string
     */
    protected function get(string $uri, array $query = [], array $headers = []): TestResponse
    {
        if ($query !== []) {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query($query);
        }

        return $this->send('GET', $uri, headers: $headers);
    }

    protected function post(string $uri, array $json = [], array $headers = []): TestResponse
    {
        return $this->send('POST', $uri, $json, $headers);
    }

    protected function put(string $uri, array $json = [], array $headers = []): TestResponse
    {
        return $this->send('PUT', $uri, $json, $headers);
    }

    protected function patch(string $uri, array $json = [], array $headers = []): TestResponse
    {
        return $this->send('PATCH', $uri, $json, $headers);
    }

    protected function delete(string $uri, ?array $json = null, array $headers = []): TestResponse
    {
        return $this->send('DELETE', $uri, $json, $headers);
    }

    /**
     * Send a request with an optional JSON body.
     *
     * @param  array<string, string>  $headers
     */
    protected function send(string $method, string $uri, ?array $json = null, array $headers = []): TestResponse
    {
        $request = Request::create(
            $uri,
            $method,
            server: $json === null ? [] : ['CONTENT_TYPE' => 'application/json'],
            content: $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR),
        );
        $request->headers->add(['Accept' => 'application/json', ...$this->defaultHeaders, ...$headers]);

        return new TestResponse(
            $this->app()->make(Kernel::class)->handle($request),
            $request,
            fn () => $this->app()->make(Generator::class)->generate(),
        );
    }
}
