<?php

namespace Legaci\Testing;

use Legaci\Auth\Jwt;
use Legaci\Auth\Tokens;
use Legaci\Auth\TokenVerifier;
use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\Mail\ArrayTransport;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Router;
use LogicException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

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
 * request's state afterwards, as a long-running worker does. Every response
 * is checked against the app's OpenAPI document, as assertMatchesOpenApi()
 * does, unless the test calls withoutContractChecks().
 */
trait MakesRequests
{
    private ?Application $application = null;

    /** @var array<string, string> */
    private array $defaultHeaders = [];

    private bool $checksContract = true;

    /** @var array{int, array}|null The route count the document was built for, and the document */
    private ?array $openApi = null;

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
     * The URL of a named route, with its domain's and module's prefixes and
     * host, so a test keeps working when they change: $this->get($this->url('invoices.show', ['id' => 7])).
     */
    protected function url(string $name, array $parameters = []): string
    {
        $this->app()->bootstrap();

        return $this->app()->make(Router::class)->url($name, $parameters);
    }

    /**
     * An uploaded file with these contents, to put in a request's data:
     * $this->post('/avatars', ['avatar' => $this->fakeFile('me.png', $png)]).
     * A request with a file is sent as multipart/form-data.
     */
    protected function fakeFile(string $name, string $contents, ?string $mimeType = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'legaci-upload-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, $mimeType, test: true);
    }

    /**
     * The emails sent so far in this test, with mail.dsn set to
     * array://default. Emails queued with Mailer::queue() are sent once a
     * worker runs them, such as queue:work --stop-when-empty.
     *
     * @return list<Email>
     */
    protected function sentEmails(): array
    {
        $transport = $this->app()->make(TransportInterface::class);

        if (! $transport instanceof ArrayTransport) {
            throw new LogicException('Set mail.dsn to array://default, such as MAIL_DSN in phpunit.xml, to read sent emails.');
        }

        return $transport->sent();
    }

    /**
     * A factory for inserting rows into the app's database:
     * $this->factory(NoteFactory::class)->create(['title' => 'Ship it']).
     *
     * @template F of Factory
     *
     * @param  class-string<F>  $class
     * @return F
     */
    protected function factory(string $class): Factory
    {
        return $this->app()->make($class);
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

    /**
     * Send every later request in this test for a tenant, named as
     * config('tenancy.identify') says: in the tenant header, or as a
     * subdomain of tenancy.domain. With "path", put the tenant in the URL;
     * with "claim", in the token's claims.
     */
    protected function onTenant(string $key): static
    {
        $config = $this->app()->make('config');

        return match ($config->get('tenancy.identify', 'header')) {
            'header' => $this->withHeaders([$config->get('tenancy.header', 'X-Tenant') => $key]),
            'subdomain' => $this->withHeaders(['Host' => "$key.".$config->get('tenancy.domain')]),
            default => throw new LogicException('onTenant() sets a header or a subdomain. With "path", put the tenant in the URL; with "claim", pass it to actingAs() as a claim.'),
        };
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
     * @param  list<string>|null  $scopes  The scopes the token grants, such as ['notes:read']; every scope when null
     */
    protected function actingAs(int|string $userId, array $claims = [], ?array $scopes = null): static
    {
        $tokens = $this->app()->make(TokenVerifier::class);

        return $this->withToken(match (true) {
            $tokens instanceof Tokens && $claims !== [] => throw new LogicException('Only JWTs carry claims, and this app uses database tokens. Set config(\'auth.tokens\') to "jwt" first.'),
            $tokens instanceof Tokens => $tokens->issue($userId, 'test', $scopes ?? ['*']),
            $tokens instanceof Jwt => $tokens->issue($userId, $claims, scopes: $scopes),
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
        $hasFile = fn (mixed $value) => $value instanceof UploadedFile || (is_array($value) && $value !== [] && array_filter($value, fn ($item) => $item instanceof UploadedFile) === $value);
        $files = array_filter($json ?? [], $hasFile);

        // Data with files goes as a multipart form, as a browser sends it.
        $request = $files !== []
            ? Request::create($uri, $method, array_diff_key($json, $files), files: $files)
            : Request::create(
                $uri,
                $method,
                server: $json === null ? [] : ['CONTENT_TYPE' => 'application/json'],
                content: $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR),
            );
        $request->headers->add(['Accept' => 'application/json', ...$this->defaultHeaders, ...$headers]);

        $response = $this->app()->make(Kernel::class)->handle($request);

        if ($response instanceof StreamedResponse) {
            // Send it into a buffer, as a client would receive it; the stream's own flushes stay in the buffer.
            $body = '';
            ob_start(function (string $chunk) use (&$body) {
                $body .= $chunk;

                return '';
            });

            try {
                $response->sendContent();
            } finally {
                ob_end_clean();
            }

            $response = new Response($body, $response->getStatusCode(), $response->headers->all());
        }

        $response = new TestResponse($response, $request, $this->openApiDocument(...));

        // Requests that matched no route, such as a 404 for an unknown URL, have no operation to check.
        if ($this->checksContract && $request->attributes->has('_legaci_route')) {
            $response->assertMatchesOpenApi();
        }

        return $response;
    }

    /**
     * Stop checking responses against the OpenAPI document for the rest of
     * this test, such as one that sends deliberately broken responses.
     */
    protected function withoutContractChecks(): static
    {
        $this->checksContract = false;

        return $this;
    }

    /**
     * The app's OpenAPI document for an API version, the latest by default,
     * built again only when routes are added.
     */
    private function openApiDocument(?string $version = null): array
    {
        $routes = count($this->app()->make(Router::class)->getRoutes());
        $key = $version ?? '';

        if (($this->openApi[$key][0] ?? null) !== $routes) {
            $this->openApi[$key] = [$routes, $this->app()->make(Generator::class)->generate($version)];
        }

        return $this->openApi[$key][1];
    }
}
