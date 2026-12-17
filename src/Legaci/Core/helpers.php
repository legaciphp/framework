<?php

use Legaci\Container\Container;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Json;
use Legaci\Http\Request;
use Legaci\Routing\Router;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

if (! function_exists('app')) {
    function app(?string $abstract = null, array $parameters = []): mixed
    {
        return $abstract === null ? Container::getInstance() : Container::getInstance()->make($abstract, $parameters);
    }
}

if (! function_exists('config')) {
    /**
     * Read a value with config('app.name'), or set values with config([...]).
     */
    function config(string|array|null $key = null, mixed $default = null): mixed
    {
        $config = app('config');

        if (is_array($key)) {
            $config->set($key);

            return null;
        }

        return $key === null ? $config : $config->get($key, $default);
    }
}

if (! function_exists('env')) {
    /**
     * Read an environment variable, converting "true", "false", "null", and
     * "empty" to their PHP values.
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return value($default);
        }

        if (! is_string($value)) {
            return $value;
        }

        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $value,
        };
    }
}

if (! function_exists('value')) {
    function value(mixed $value, mixed ...$arguments): mixed
    {
        return $value instanceof Closure ? $value(...$arguments) : $value;
    }
}

if (! function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        return app()->basePath($path);
    }
}

if (! function_exists('app_path')) {
    function app_path(string $path = ''): string
    {
        return app()->path($path);
    }
}

if (! function_exists('config_path')) {
    function config_path(string $path = ''): string
    {
        return app()->configPath($path);
    }
}

if (! function_exists('public_path')) {
    function public_path(string $path = ''): string
    {
        return app()->publicPath($path);
    }
}

if (! function_exists('resource_path')) {
    function resource_path(string $path = ''): string
    {
        return app()->resourcePath($path);
    }
}

if (! function_exists('storage_path')) {
    function storage_path(string $path = ''): string
    {
        return app()->storagePath($path);
    }
}

if (! function_exists('request')) {
    function request(?string $key = null, mixed $default = null): mixed
    {
        $request = app(Request::class);

        return $key === null ? $request : $request->input($key, $default);
    }
}

if (! function_exists('response')) {
    /**
     * A JSON response: response(new UserOutput(...), 201).
     */
    function response(mixed $data = null, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse(app(Json::class)->normalize($data), $status, $headers);
    }
}

if (! function_exists('route')) {
    function route(string $name, array $parameters = [], bool $absolute = true): string
    {
        return app(Router::class)->url($name, $parameters, $absolute);
    }
}

if (! function_exists('abort')) {
    function abort(int $code, string $message = '', array $headers = []): never
    {
        throw new HttpException($code, $message, $headers);
    }
}
