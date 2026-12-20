<?php

namespace Legaci\Testing;

use Closure;
use Legaci\Http\EventStream;
use Legaci\Http\Request;
use LogicException;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * A response from MakesRequests, with assertions that chain. A failed
 * assertion shows the request and the response body, so a 422 or 500 says
 * why without another run.
 */
final class TestResponse
{
    /**
     * @param  (Closure(?string): array)|null  $openApi  Builds the app's OpenAPI document, for assertMatchesOpenApi()
     */
    public function __construct(public readonly Response $response, public readonly Request $request, private ?Closure $openApi = null)
    {
    }

    /**
     * The response keeps the API's contract: its status is one the matched
     * operation documents, and its body fits that status's schema, with no
     * fields the schema leaves out. The TypeScript client and anyone reading
     * the docs rely on exactly that.
     */
    public function assertMatchesOpenApi(): self
    {
        if ($this->openApi === null) {
            throw new LogicException('assertMatchesOpenApi() needs the app; send the request with MakesRequests.');
        }

        // Round-trip through JSON, as a client reads the document.
        // A versioned route is checked against its own version's document.
        $version = $this->request->attributes->get('_legaci_route')?->getVersion();
        $document = json_decode((string) json_encode(($this->openApi)($version)), true);
        $errors = (new Contract($document))->check($this->request, $this->response);

        Assert::assertSame(0, count($errors), "The response breaks the OpenAPI contract:\n- ".implode("\n- ", $errors).$this->context());

        return $this;
    }

    /**
     * The server-sent events of a streamed response, each with its name
     * (null for an unnamed event) and its decoded JSON data.
     *
     * @return list<array{event: ?string, data: mixed}>
     */
    public function events(): array
    {
        return array_map(
            fn (array $event) => ['event' => $event['event'], 'data' => json_decode($event['data'], true)],
            EventStream::parse((string) $this->response->getContent()),
        );
    }

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * The decoded JSON body, or the value at a dot path such as
     * "data.0.name"; null when the path doesn't exist.
     */
    public function json(?string $path = null): mixed
    {
        return $this->find($path)[1];
    }

    public function assertStatus(int $status): self
    {
        Assert::assertSame($status, $this->status(), "Expected status $status but got {$this->status()}.".$this->context());

        return $this;
    }

    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    public function assertCreated(): self
    {
        return $this->assertStatus(201);
    }

    public function assertNoContent(): self
    {
        return $this->assertStatus(204);
    }

    public function assertUnauthorized(): self
    {
        return $this->assertStatus(401);
    }

    public function assertForbidden(): self
    {
        return $this->assertStatus(403);
    }

    public function assertNotFound(): self
    {
        return $this->assertStatus(404);
    }

    /**
     * A 422 with errors on these fields: a list names fields that must have
     * an error, and a field => message pair needs that exact message:
     * assertInvalid(['email', 'name' => 'This field is required.']).
     *
     * @param  array<int|string, string>  $errors
     */
    public function assertInvalid(array $errors): self
    {
        $this->assertStatus(422);
        $actual = $this->json('errors') ?? [];

        foreach ($errors as $field => $message) {
            if (is_int($field)) {
                [$field, $message] = [$message, null];
            }

            Assert::assertArrayHasKey($field, $actual, "Expected a validation error for [$field].".$this->context());

            if ($message !== null) {
                Assert::assertContains($message, $actual[$field], "Expected [$field] to have the error \"$message\".".$this->context());
            }
        }

        return $this;
    }

    /**
     * The body contains $subset: every key it lists, at any depth, with the
     * same value. Other keys may be present too; lists match by position.
     */
    public function assertJson(array $subset): self
    {
        $this->assertSubset($subset, $this->json(), '');

        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): self
    {
        [$found, $actual] = $this->find($path);

        Assert::assertTrue($found, "Expected the JSON path [$path] to exist.".$this->context());
        Assert::assertSame($expected, $actual, "Unexpected value at [$path].".$this->context());

        return $this;
    }

    /**
     * The list at $path, or the whole body, has $count items.
     */
    public function assertJsonCount(int $count, ?string $path = null): self
    {
        $value = $this->json($path);

        Assert::assertIsArray($value, 'Expected a list at ['.($path ?? 'the root').'].'.$this->context());
        Assert::assertCount($count, $value, 'Unexpected item count at ['.($path ?? 'the root').'].'.$this->context());

        return $this;
    }

    public function assertHeader(string $name, ?string $value = null): self
    {
        Assert::assertTrue($this->response->headers->has($name), "Expected the header [$name].".$this->context());

        if ($value !== null) {
            Assert::assertSame($value, $this->response->headers->get($name), "Unexpected value for the header [$name].".$this->context());
        }

        return $this;
    }

    public function assertHeaderMissing(string $name): self
    {
        Assert::assertFalse($this->response->headers->has($name), "Unexpected header [$name]: {$this->response->headers->get($name)}.".$this->context());

        return $this;
    }

    private function assertSubset(array $expected, mixed $actual, string $path): void
    {
        foreach ($expected as $key => $value) {
            $at = ltrim("$path.$key", '.');

            Assert::assertTrue(is_array($actual) && array_key_exists($key, $actual), "Expected the JSON path [$at] to exist.".$this->context());

            if (is_array($value) && is_array($actual[$key]) && $value !== []) {
                $this->assertSubset($value, $actual[$key], $at);
            } else {
                Assert::assertSame($value, $actual[$key], "Unexpected value at [$at].".$this->context());
            }
        }
    }

    /**
     * @return array{bool, mixed} Whether the path exists, and its value
     */
    private function find(?string $path): array
    {
        $value = json_decode((string) $this->response->getContent(), true);

        foreach ($path === null ? [] : explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return [false, null];
            }

            $value = $value[$segment];
        }

        return [true, $value];
    }

    private function context(): string
    {
        $body = (string) $this->response->getContent();

        if (strlen($body) > 2000) {
            $body = substr($body, 0, 2000).'…';
        }

        return "\n\n{$this->request->getMethod()} {$this->request->getRequestUri()} answered {$this->status()}:\n".($body === '' ? '(empty body)' : $body);
    }
}
