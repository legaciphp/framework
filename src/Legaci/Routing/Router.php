<?php

namespace Legaci\Routing;

use Closure;
use FilesystemIterator;
use InvalidArgumentException;
use Legaci\Container\Container;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Input;
use Legaci\Http\Json;
use Legaci\Http\Middleware;
use Legaci\Http\Request;
use Legaci\Pipeline\Pipeline;
use Legaci\Routing\Attributes\Route as RouteAttribute;
use Legaci\Validation\Validator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Registers routes, from code or from attributes on controllers, and matches
 * them with Symfony Routing.
 *
 * @method RouteRegistrar prefix(string $prefix)
 * @method RouteRegistrar name(string $name)
 * @method RouteRegistrar middleware(string|array $middleware)
 */
class Router
{
    /** @var list<Route> */
    protected array $routes = [];

    /** @var list<array{prefix: string, middleware: list<string>, as: string}> */
    protected array $groupStack = [];

    public function __construct(protected Container $container, protected Middleware $middleware)
    {
    }

    public function get(string $uri, mixed $action): Route
    {
        return $this->addRoute(['GET'], $uri, $action);
    }

    public function post(string $uri, mixed $action): Route
    {
        return $this->addRoute(['POST'], $uri, $action);
    }

    public function put(string $uri, mixed $action): Route
    {
        return $this->addRoute(['PUT'], $uri, $action);
    }

    public function patch(string $uri, mixed $action): Route
    {
        return $this->addRoute(['PATCH'], $uri, $action);
    }

    public function delete(string $uri, mixed $action): Route
    {
        return $this->addRoute(['DELETE'], $uri, $action);
    }

    public function options(string $uri, mixed $action): Route
    {
        return $this->addRoute(['OPTIONS'], $uri, $action);
    }

    public function any(string $uri, mixed $action): Route
    {
        return $this->addRoute(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $uri, $action);
    }

    public function match(array $methods, string $uri, mixed $action): Route
    {
        return $this->addRoute(array_map('strtoupper', $methods), $uri, $action);
    }

    public function addRoute(array $methods, string $uri, mixed $action): Route
    {
        $group = end($this->groupStack) ?: ['prefix' => '', 'middleware' => [], 'as' => ''];

        $route = (new Route($methods, $this->joinUri($group['prefix'], $uri), $action))
            ->middleware($group['middleware'])
            ->name($group['as']);

        return $this->routes[] = $route;
    }

    /**
     * Share a prefix, middleware, and name prefix ("as") across routes defined
     * in a closure or a route file.
     */
    public function group(array $attributes, Closure|string $routes): void
    {
        $parent = end($this->groupStack) ?: ['prefix' => '', 'middleware' => [], 'as' => ''];

        $this->groupStack[] = [
            'prefix' => $this->joinUri($parent['prefix'], $attributes['prefix'] ?? ''),
            'middleware' => [...$parent['middleware'], ...(array) ($attributes['middleware'] ?? [])],
            'as' => $parent['as'].($attributes['as'] ?? ''),
        ];

        try {
            $routes instanceof Closure ? $routes($this) : (static fn (Router $router) => require $routes)($this);
        } finally {
            array_pop($this->groupStack);
        }
    }

    /**
     * Register the attribute routes of every *Controller.php class under
     * $directory, whose classes live in $namespace. Files load in path
     * order, so matching order is the same on every machine.
     */
    public function discover(string $directory, string $namespace): void
    {
        $directory = rtrim($directory, '\/');
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), 'Controller.php')) {
                $files[] = substr($file->getPathname(), strlen($directory) + 1, -4);
            }
        }

        sort($files);

        foreach ($files as $relative) {
            $class = rtrim($namespace, '\\').'\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

            if (class_exists($class)) {
                $this->registerController($class);
            }
        }
    }

    /**
     * Register the routes declared with attributes on a controller's public
     * methods. A route on __invoke points at the class itself.
     */
    public function registerController(string $class): void
    {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $definition = $attribute->newInstance();
                $action = $method->getName() === '__invoke' ? $class : [$class, $method->getName()];

                $route = $this->addRoute($definition->methods, $definition->uri, $action)
                    ->middleware($definition->middleware)
                    ->where($definition->where);

                if ($definition->name !== null) {
                    $route->name($definition->name);
                }

                if ($definition->status !== null) {
                    $route->status($definition->status);
                }
            }
        }
    }

    public function __call(string $method, array $parameters): RouteRegistrar
    {
        return (new RouteRegistrar($this))->$method(...$parameters);
    }

    /**
     * @return list<Route>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function has(string $name): bool
    {
        foreach ($this->routes as $route) {
            if ($route->getName() === $name) {
                return true;
            }
        }

        return false;
    }

    public function dispatch(Request $request): Response
    {
        [$route, $parameters] = $this->findRoute($request);

        $request->attributes->add(['_legaci_route' => $route, '_route' => $route->getName(), '_route_params' => $parameters]);
        $this->container->instance(Request::class, $request);

        return (new Pipeline($this->container))
            ->send($request)
            ->through($this->gatherMiddleware($route))
            ->then(function (Request $request) use ($route, $parameters) {
                $action = $this->resolveAction($route->action);
                $result = $this->container->call($action, [...$parameters, ...$this->resolveInputs($action, $request)]);
                $response = $this->toResponse($result);

                if ($route->getStatus() !== null && ! $result instanceof Response) {
                    $response->setStatusCode($route->getStatus());
                }

                return $response;
            });
    }

    /**
     * Build and validate the action's Input parameters from the request.
     *
     * @return array<string, Input>
     */
    protected function resolveInputs(mixed $action, Request $request): array
    {
        $action = is_string($action) ? explode('@', $action, 2) : $action;
        $reflector = is_array($action) ? new ReflectionMethod($action[0], $action[1]) : new ReflectionFunction($action);
        $inputs = [];

        foreach ($reflector->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Input::class)) {
                $inputs[$parameter->getName()] = $this->container->make(Validator::class)->make($type->getName(), $request->all());
            }
        }

        return $inputs;
    }

    /**
     * Generate the URL of a named route.
     */
    public function url(string $name, array $parameters = [], bool $absolute = true): string
    {
        $context = $this->container->bound(Request::class)
            ? (new RequestContext())->fromRequest($this->container->make(Request::class))
            : new RequestContext();

        try {
            return (new UrlGenerator($this->compile(), $context))
                ->generate($name, $parameters, $absolute ? UrlGenerator::ABSOLUTE_URL : UrlGenerator::ABSOLUTE_PATH);
        } catch (RouteNotFoundException) {
            throw new InvalidArgumentException("Route [$name] not defined.");
        }
    }

    /**
     * Convert whatever an action returned into a response: null becomes
     * 204 No Content, scalars become plain text, and arrays and objects,
     * such as output classes, become JSON.
     */
    public function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result === null => new Response('', Response::HTTP_NO_CONTENT),
            is_scalar($result) => new Response((string) $result, headers: ['Content-Type' => 'text/plain; charset=UTF-8']),
            default => new JsonResponse($this->container->make(Json::class)->normalize($result)),
        };
    }

    /**
     * @return array{Route, array<string, mixed>}
     */
    protected function findRoute(Request $request): array
    {
        $matcher = new UrlMatcher($this->compile(), (new RequestContext())->fromRequest($request));

        try {
            $attributes = $matcher->matchRequest($request);
        } catch (ResourceNotFoundException) {
            throw new HttpException(404, 'Not Found');
        } catch (MethodNotAllowedException $e) {
            throw new HttpException(405, 'Method Not Allowed', ['Allow' => implode(', ', $e->getAllowedMethods())]);
        }

        // Omitted optional parameters match as null; drop them so the
        // action's own default value applies.
        $parameters = array_filter($attributes, fn (mixed $value, string $key) => $key[0] !== '_' && $value !== null, ARRAY_FILTER_USE_BOTH);

        return [$this->routes[$attributes['_index']], $parameters];
    }

    protected function compile(): RouteCollection
    {
        $collection = new RouteCollection();

        foreach ($this->routes as $index => $route) {
            $collection->add($route->getName() ?? "legaci.route.$index", $route->toSymfonyRoute($index));
        }

        return $collection;
    }

    /**
     * Expand middleware groups and aliases into class names, keeping any
     * ":parameters" suffix.
     */
    protected function gatherMiddleware(Route $route): array
    {
        $groups = $this->middleware->getGroups();
        $aliases = $this->middleware->getAliases();
        $resolved = [];

        foreach ($route->getMiddleware() as $middleware) {
            foreach ($groups[$middleware] ?? [$middleware] as $item) {
                [$name, $parameters] = array_pad(explode(':', $item, 2), 2, null);
                $resolved[] = ($aliases[$name] ?? $name).($parameters === null ? '' : ":$parameters");
            }
        }

        return array_values(array_unique($resolved));
    }

    protected function resolveAction(mixed $action): mixed
    {
        if (is_string($action) && ! str_contains($action, '@')) {
            return [$action, '__invoke'];
        }

        return $action;
    }

    protected function joinUri(string $prefix, string $uri): string
    {
        return '/'.trim(trim($prefix, '/').'/'.trim($uri, '/'), '/');
    }
}
