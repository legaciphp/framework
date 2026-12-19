<?php

namespace Legaci\Http;

use Legaci\Http\Exceptions\MalformedJsonException;
use Legaci\Routing\Route;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Symfony's request with input helpers for API payloads.
 */
class Request extends SymfonyRequest
{
    public static function capture(): static
    {
        static::enableHttpMethodParameterOverride();

        return static::createFromGlobals();
    }

    /**
     * All input: query string, then form or JSON body, which wins on conflict.
     * A multipart form's uploaded files sit beside its fields.
     *
     * @throws MalformedJsonException when a JSON body is malformed or not an object
     */
    public function all(): array
    {
        return array_replace($this->query->all(), $this->isJson() ? $this->json() : array_replace_recursive($this->request->all(), $this->files->all()));
    }

    protected function json(): array
    {
        $content = $this->getContent();

        if (trim($content) === '') {
            return [];
        }

        $data = json_decode($content, true);

        if (! is_array($data)) {
            throw new MalformedJsonException();
        }

        return $data;
    }

    public function input(?string $key = null, mixed $default = null): mixed
    {
        $input = $this->all();

        if ($key === null) {
            return $input;
        }

        foreach (explode('.', $key) as $segment) {
            if (! is_array($input) || ! array_key_exists($segment, $input)) {
                return $default;
            }

            $input = $input[$segment];
        }

        return $input;
    }

    public function only(string ...$keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * The matched route, or one of its parameters when $parameter is given.
     */
    public function route(?string $parameter = null, mixed $default = null): mixed
    {
        $route = $this->attributes->get('_legaci_route');

        if ($parameter === null) {
            return $route;
        }

        return $this->attributes->get('_route_params', [])[$parameter] ?? $default;
    }

    public function isJson(): bool
    {
        return str_contains((string) $this->headers->get('Content-Type'), 'json');
    }

    public function routeIs(string $name): bool
    {
        return $this->route() instanceof Route && fnmatch($name, (string) $this->route()->getName());
    }
}
