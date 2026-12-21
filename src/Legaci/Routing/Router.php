<?php

namespace Legaci\Routing;

use Closure;
use FilesystemIterator;
use Generator;
use InvalidArgumentException;
use Legaci\Auth\Authorize;
use Legaci\Auth\RequireScopes;
use Legaci\Auth\Scope;
use Legaci\Auth\Can;
use Legaci\Container\Container;
use Legaci\Core\Exceptions\Handler;
use Legaci\Http\EventStream;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Exceptions\NoMatchingRouteException;
use Legaci\Http\Input;
use Legaci\Http\Json;
use Legaci\Http\Middleware;
use Legaci\Http\Idempotent;
use Legaci\Http\RateLimit;
use Legaci\Http\Request;
use Legaci\Pipeline\Pipeline;
use Legaci\Routing\Attributes\Deprecated;
use Legaci\Routing\Attributes\Route as RouteAttribute;
use Legaci\Routing\Attributes\Since;
use Legaci\Routing\Attributes\Until;
use Legaci\Validation\Validator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Throwable;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use WeakMap;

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

    /** @var WeakMap<Route, array<string, class-string<Input>>>|null Each route's Input parameters, found once. */
    protected ?WeakMap $inputParameters = null;

    /** @var array{fingerprint: string, matcher: array, generator: array}|null */
    protected ?array $compiled = null;

    /** @var array{fingerprint: string, matcher: array, generator: array}|null Compiled routes from the route cache. */
    protected ?array $cachedCompiled = null;

    /** @var array<string, list<array>> Controller route definitions by namespace, scanned or cached. */
    protected array $discovered = [];

    /** @var list<array{prefix: string, middleware: list<string>, as: string, host: ?string, base?: ?string}> */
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

    /**
     * @param  list<string>  $methods
     */
    public function match(array $methods, string $uri, mixed $action): Route
    {
        return $this->addRoute(array_map('strtoupper', $methods), $uri, $action);
    }

    /**
     * Add a route. With a $version, its URI gets the version after the
     * prefix of the group marked "versioned", or first without one, as in
     * /api/v2/billing/invoices, and its name gets "v2." first.
     *
     * @param  list<string>  $methods
     */
    public function addRoute(array $methods, string $uri, mixed $action, ?string $version = null): Route
    {
        $group = end($this->groupStack) ?: ['prefix' => '', 'middleware' => [], 'as' => '', 'host' => null];
        $uri = $this->joinUri($group['prefix'], $uri);

        if ($version !== null) {
            $base = $group['base'] ?? '/';
            $uri = $this->joinUri($this->joinUri($base, $version), substr($uri, strlen(rtrim($base, '/'))));
        }

        $route = (new Route($methods, $uri, $action))
            ->middleware($group['middleware'])
            ->name($group['as'])
            ->host($group['host'])
            ->version($version);

        $this->compiled = null;

        return $this->routes[] = $route;
    }

    /**
     * Share a prefix, middleware, name prefix ("as"), and host across routes
     * defined in a closure or a route file. "versioned" => true puts the
     * API version of versioned routes inside right after this prefix.
     *
     * @param  array{prefix?: string, middleware?: string|list<string>, as?: string, host?: string|null, versioned?: bool}  $attributes
     */
    public function group(array $attributes, Closure|string $routes): void
    {
        $parent = end($this->groupStack) ?: ['prefix' => '', 'middleware' => [], 'as' => '', 'host' => null];

        $this->groupStack[] = [
            'prefix' => $this->joinUri($parent['prefix'], $attributes['prefix'] ?? ''),
            'middleware' => [...$parent['middleware'], ...(array) ($attributes['middleware'] ?? [])],
            'as' => $parent['as'].($attributes['as'] ?? ''),
            'host' => $attributes['host'] ?? $parent['host'],
        ];

        // Versioned routes inside take their version after this group's prefix.
        $this->groupStack[array_key_last($this->groupStack)]['base'] = ! empty($attributes['versioned'])
            ? end($this->groupStack)['prefix']
            : $parent['base'] ?? null;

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
        // A route cache from `legaci optimize` skips the scan and reflection.
        foreach ($this->discovered[$namespace] ??= $this->scan($directory, $namespace) as $definition) {
            $this->addDefinition($definition);
        }
    }

    /**
     * Register the routes declared with attributes on a controller's public
     * methods. A route on __invoke points at the class itself.
     *
     * @param  class-string  $class
     */
    public function registerController(string $class): void
    {
        foreach ($this->controllerDefinitions($class) as $definition) {
            $this->addDefinition($definition);
        }
    }

    /**
     * Use a route cache written by `legaci optimize`: controller routes by
     * namespace, and the compiled routes with a fingerprint of the route list
     * they were compiled from.
     *
     * @param  array{controllers: array<string, list<array>>, compiled: array{fingerprint: string, matcher: array, generator: array}}  $cache
     */
    public function loadCache(array $cache): void
    {
        $this->discovered = $cache['controllers'];
        $this->cachedCompiled = $cache['compiled'];
    }

    /**
     * The route cache for `legaci optimize` to write.
     */
    public function cache(): array
    {
        return ['controllers' => $this->discovered, 'compiled' => $this->compiled()];
    }

    /**
     * @return list<array> Route definitions, in file path order, so matching
     *                     order is the same on every machine
     */
    protected function scan(string $directory, string $namespace): array
    {
        $directory = rtrim($directory, '\/');
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), 'Controller.php')) {
                $files[] = substr($file->getPathname(), strlen($directory) + 1, -4);
            }
        }

        sort($files);
        $definitions = [];

        foreach ($files as $relative) {
            $class = rtrim($namespace, '\\').'\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

            if (class_exists($class)) {
                array_push($definitions, ...$this->controllerDefinitions($class));
            }
        }

        return $definitions;
    }

    /**
     * Read a controller's route attributes into plain arrays that can be cached.
     *
     * @param  class-string  $class
     * @return list<array>
     */
    protected function controllerDefinitions(string $class): array
    {
        $definitions = [];

        $reflection = new ReflectionClass($class);
        // @phpstan-ignore property.notFound ($attribute is Since::class or Until::class, which both have $version)
        $version = fn (ReflectionMethod $method, string $attribute) => ($method->getAttributes($attribute)[0] ?? $reflection->getAttributes($attribute)[0] ?? null)?->newInstance()->version;

        $controllerDeprecation = ($reflection->getAttributes(Deprecated::class)[0] ?? null)?->newInstance();

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getAttributes(RouteAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                $this->refuseForeignDeprecated($class, [...$reflection->getAttributes(), ...$method->getAttributes()]);
            }

            $deprecated = ($method->getAttributes(Deprecated::class)[0] ?? null)?->newInstance() ?? $controllerDeprecation;
            $since = $version($method, Since::class);
            $until = $version($method, Until::class);

            // Rate limits, #[Scope] scopes, #[Can] abilities, and then #[Idempotent] run after the route's own middleware, such as auth.
            $guards = [
                ...array_map(fn (ReflectionAttribute $limit) => $limit->newInstance()->middleware(), $method->getAttributes(RateLimit::class)),
                ...array_map(fn (ReflectionAttribute $scope) => RequireScopes::class.':'.implode(',', $scope->newInstance()->scopes), $method->getAttributes(Scope::class)),
                ...array_map(fn (ReflectionAttribute $can) => Authorize::class.':'.$can->newInstance()->ability, $method->getAttributes(Can::class)),
                ...array_map(fn (ReflectionAttribute $idempotent) => $idempotent->newInstance()->middleware(), $method->getAttributes(Idempotent::class)),
            ];

            foreach ($method->getAttributes(RouteAttribute::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $route = $attribute->newInstance();
                $definitions[] = [
                    'action' => $method->getName() === '__invoke' ? $class : [$class, $method->getName()],
                    'methods' => $route->methods,
                    'uri' => $route->uri,
                    'name' => $route->name,
                    'middleware' => [...(array) $route->middleware, ...$guards],
                    'where' => $route->where,
                    'status' => $route->status,
                    'errors' => $route->errors,
                    'since' => $since,
                    'until' => $until,
                    'deprecated' => $deprecated === null ? null : [$deprecated->since, $deprecated->sunset, $deprecated->link],
                ];
            }
        }

        return $definitions;
    }

    /**
     * Without its import, #[Deprecated] names a class in the controller's
     * namespace, or PHP's own, and silently deprecates nothing.
     *
     * @param  list<ReflectionAttribute<object>>  $attributes
     */
    private function refuseForeignDeprecated(string $class, array $attributes): void
    {
        foreach ($attributes as $attribute) {
            if ($attribute->getName() !== Deprecated::class && preg_match('/(^|\\\\)Deprecated$/', $attribute->getName())) {
                throw new LogicException("$class has #[{$attribute->getName()}]; import Legaci\\Routing\\Attributes\\Deprecated to deprecate a route.");
            }
        }
    }

    /**
     * Register a controller route: once, or with app.versions set, once in
     * each version from its #[Since] to its #[Until].
     */
    protected function addDefinition(array $definition): void
    {
        $versions = $this->versions();
        $since = $definition['since'] ?? null;
        $until = $definition['until'] ?? null;

        if ($versions->all() === [] && ($since ?? $until) !== null) {
            throw new LogicException("Route [{$definition['uri']}] has #[Since] or #[Until], but app.versions lists no API versions.");
        }

        foreach ($versions->all() === [] ? [null] : $versions->between($since, $until) as $version) {
            $route = $this->addRoute($definition['methods'], $definition['uri'], $definition['action'], $version)
                ->middleware($definition['middleware'])
                ->where($definition['where']);

            if ($definition['name'] !== null) {
                $route->name($definition['name']);
            }

            if ($definition['status'] !== null) {
                $route->status($definition['status']);
            }

            // Route caches from before errors existed don't have the key.
            $route->errors($definition['errors'] ?? []);

            if (($definition['deprecated'] ?? null) !== null) {
                $route->deprecated(...$definition['deprecated']);
            }
        }
    }

    protected function versions(): ApiVersions
    {
        return $this->container->make(ApiVersions::class);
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
                $result = $this->container->call($action, [...$parameters, ...$this->resolveInputs($route, $request)]);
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
    protected function resolveInputs(Route $route, Request $request): array
    {
        $this->inputParameters ??= new WeakMap();
        $inputs = [];

        if (! isset($this->inputParameters[$route])) {
            $this->inputParameters[$route] = [];

            foreach ($route->reflectAction()->getParameters() as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Input::class)) {
                    $this->inputParameters[$route][$parameter->getName()] = $type->getName();
                }
            }
        }

        foreach ($this->inputParameters[$route] as $name => $class) {
            $inputs[$name] = $this->container->make(Validator::class)->make($class, $request->all());
        }

        return $inputs;
    }

    /**
     * Generate the URL of a named route. With API versions, a name without
     * one, such as "notes.index", is the latest version's.
     */
    public function url(string $name, array $parameters = [], bool $absolute = true): string
    {
        $context = $this->container->bound(Request::class)
            ? (new RequestContext())->fromRequest($this->container->make(Request::class))
            : new RequestContext();

        $generator = new CompiledUrlGenerator($this->compiled()['generator'], $context);
        $type = $absolute ? UrlGenerator::ABSOLUTE_URL : UrlGenerator::ABSOLUTE_PATH;

        try {
            return $generator->generate($name, $parameters, $type);
        } catch (RouteNotFoundException) {
            // "notes.index" means the latest version's, "v2.notes.index".
            try {
                return ($latest = $this->versions()->latest()) === null ? throw new RouteNotFoundException() : $generator->generate("$latest.$name", $parameters, $type);
            } catch (RouteNotFoundException) {
                throw new InvalidArgumentException("Route [$name] not defined.");
            }
        }
    }

    /**
     * Convert whatever an action returned into a response: null becomes
     * 204 No Content, scalars become plain text, a generator becomes a
     * stream of server-sent events, and arrays and objects, such as output
     * classes, become JSON.
     */
    public function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result instanceof Generator => new EventStream(
                $result,
                fn (mixed $data) => json_encode($this->container->make(Json::class)->normalize($data), JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_THROW_ON_ERROR),
                function (Throwable $e) {
                    $handler = $this->container->make(Handler::class);
                    $handler->report($e);

                    return (string) $handler->render($this->container->make(Request::class), $e)->getContent();
                },
            ),
            $result === null => new Response('', Response::HTTP_NO_CONTENT),
            // Numbers and booleans are JSON, so false isn't an empty body and clients get their type back.
            is_string($result) => new Response($result, headers: ['Content-Type' => 'text/plain; charset=UTF-8']),
            default => new JsonResponse($this->container->make(Json::class)->normalize($result)),
        };
    }

    /**
     * @return array{Route, array<string, mixed>}
     */
    protected function findRoute(Request $request): array
    {
        $matcher = new CompiledUrlMatcher($this->compiled()['matcher'], (new RequestContext())->fromRequest($request));

        try {
            $attributes = $matcher->matchRequest($request);
        } catch (ResourceNotFoundException) {
            throw new NoMatchingRouteException();
        } catch (MethodNotAllowedException $e) {
            throw new HttpException(405, 'Method Not Allowed', ['Allow' => implode(', ', $e->getAllowedMethods())]);
        }

        // Omitted optional parameters match as null; drop them so the
        // action's own default value applies.
        $parameters = array_filter($attributes, fn (mixed $value, string $key) => $key[0] !== '_' && $value !== null, ARRAY_FILTER_USE_BOTH);

        return [$this->routes[$attributes['_index']], $parameters];
    }

    /**
     * The routes compiled for Symfony's matcher and URL generator, built once
     * and rebuilt only after a route is added. Compiling turns every route
     * into regular expressions, which is too slow to repeat per request.
     *
     * @return array{fingerprint: string, matcher: array, generator: array}
     */
    protected function compiled(): array
    {
        if ($this->compiled === null) {
            $fingerprint = $this->fingerprint();

            if (($this->cachedCompiled['fingerprint'] ?? null) === $fingerprint) {
                $this->compiled = $this->cachedCompiled;
            } else {
                $collection = $this->compile();
                $this->compiled = [
                    'fingerprint' => $fingerprint,
                    'matcher' => (new CompiledUrlMatcherDumper($collection))->getCompiledRoutes(),
                    'generator' => (new CompiledUrlGeneratorDumper($collection))->getCompiledRoutes(),
                ];
            }
        }

        return $this->compiled;
    }

    /**
     * Identify the route list as it would compile: a cached compilation is
     * used only when the routes it was built from are unchanged.
     */
    protected function fingerprint(): string
    {
        $parts = [];

        foreach ($this->routes as $route) {
            $parts[] = [$route->methods, $route->uri, $route->getName(), $route->getWheres(), $route->getHost()];
        }

        return md5(serialize($parts));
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
    public function gatherMiddleware(Route $route): array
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
