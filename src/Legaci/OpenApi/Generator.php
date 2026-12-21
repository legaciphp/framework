<?php

namespace Legaci\OpenApi;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use JsonSerializable;
use Legaci\Auth\Authenticate;
use Legaci\Auth\Authorize;
use Legaci\Auth\RequireScopes;
use Legaci\Config\Repository;
use Legaci\Database\Attributes\Relation;
use Legaci\Database\Filter;
use Legaci\Database\Sort;
use Legaci\Http\FieldNames;
use Legaci\Http\Idempotency;
use Legaci\Http\Input;
use Legaci\Http\Preconditions;
use Legaci\Http\Throttle;
use Legaci\Modules\Modules;
use Legaci\Pagination\CursorMeta;
use Legaci\Pagination\CursorPage;
use Legaci\Pagination\Page;
use Legaci\Pagination\PageMeta;
use Legaci\Routing\ApiVersions;
use Legaci\Routing\Route;
use Legaci\Routing\Router;
use Legaci\Tenancy\IdentifyTenant;
use Legaci\Validation\Rules\Email;
use Legaci\Validation\Rules\Length;
use Legaci\Validation\Rules\ListOf;
use Legaci\Validation\Rules\Max;
use Legaci\Validation\Rules\Min;
use Legaci\Validation\Rules\Pattern;
use Legaci\Validation\Rules\Required;
use Legaci\Validation\Rules\Rule;
use Legaci\Validation\Rules\Url;
use Legaci\Webhooks\Webhooks;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

/**
 * Builds an OpenAPI 3.1 document from the registered routes. Input
 * parameters become request bodies (or query parameters on GET and DELETE),
 * return types become responses, validation rules become schema
 * constraints, and field names follow FieldNames, so the document describes
 * what the framework actually accepts and sends.
 */
final class Generator
{
    private const SCALARS = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean'];

    private const PROBLEM_MEMBERS = [
        'type' => ['type' => 'string', 'description' => 'A URI that names the kind of problem; "about:blank" when the status says it all.'],
        'title' => ['type' => 'string', 'description' => 'A short summary, the same for every problem of this type.'],
        'status' => ['type' => 'integer'],
        'detail' => ['type' => 'string', 'description' => 'What went wrong this time.'],
    ];

    /** RFC 9457 problems. Clients must ignore members they don't know, so any others may appear. */
    private const ERROR_SCHEMAS = [
        'Problem' => [
            'type' => 'object',
            'properties' => self::PROBLEM_MEMBERS,
            'required' => ['type', 'title', 'status'],
            'additionalProperties' => true,
        ],
        'ValidationProblem' => [
            'type' => 'object',
            'properties' => self::PROBLEM_MEMBERS + [
                'errors' => [
                    'type' => 'object',
                    'description' => 'Error messages keyed by field path, such as "items.0.quantity".',
                    'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
            'required' => ['type', 'title', 'status', 'errors'],
            'additionalProperties' => true,
        ],
    ];

    /** @var array<string, string> Class name to component name. */
    private array $schemaNames = [];

    /** @var array<string, array|stdClass> */
    private array $schemas = [];

    /** Whether any route requires a bearer token. */
    private bool $usesBearerAuth = false;

    public function __construct(private Router $router, private FieldNames $names, private Repository $config, private ?Modules $modules = null, private ?Webhooks $webhooks = null)
    {
    }

    /**
     * The document for one API version, the latest by default: its routes
     * and the routes that aren't versioned. A deprecated version's
     * operations are marked deprecated.
     */
    public function generate(?string $version = null): array
    {
        $versions = new ApiVersions($this->config);
        $version ??= $versions->latest();

        if ($version !== null && $versions->between($version, $version) === []) {
            throw new InvalidArgumentException("There is no API version [$version].");
        }

        $lifecycle = $version === null ? null : $versions->lifecycle($version);
        $this->schemas = [];
        $this->usesBearerAuth = false;
        // Reserve the error schema names so an app class can't take them.
        $this->schemaNames = array_combine(
            array_map(fn (string $name) => "\0$name", array_keys(self::ERROR_SCHEMAS)),
            array_keys(self::ERROR_SCHEMAS),
        );

        $paths = [];
        $operationIds = [];

        foreach ($this->router->getRoutes() as $route) {
            if ($route->getVersion() !== null && $route->getVersion() !== $version) {
                continue;
            }

            $path = preg_replace('/\{(\w+)\?\}/', '{$1}', $route->uri);

            foreach ($route->methods as $method) {
                $operation = $this->deprecate($this->operation($route, $method), $route, $route->getVersion() === null ? null : $lifecycle);

                $id = $operation['operationId'];

                for ($n = 2; isset($operationIds[$id]); $n++) {
                    $id = $operation['operationId'].'_'.$n;
                }

                $operationIds[$id] = true;
                $operation['operationId'] = $id;
                $paths[$path][strtolower($method)] = $operation;
            }
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => (string) $this->config->get('app.name', 'Legaci'),
                'version' => $version ?? (string) $this->config->get('app.version', '1.0.0'),
            ],
        ];

        if ($url = $this->config->get('app.url')) {
            $document['servers'] = [['url' => $url]];
        }

        $document['paths'] = $paths ?: new stdClass();

        if (($webhooks = $this->webhooks()) !== []) {
            $document['webhooks'] = $webhooks;
        }

        if ($this->schemas !== []) {
            ksort($this->schemas);
            $document['components'] = ['schemas' => $this->schemas];
        }

        if ($this->usesBearerAuth) {
            $document['components']['securitySchemes'] = ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']
                + ($this->config->get('auth.tokens') === 'jwt' ? ['bearerFormat' => 'JWT'] : [])];
        }

        return $document;
    }

    /**
     * The events the app sends with Webhooks::send(), as OpenAPI 3.1 webhooks:
     * a signed POST of the Standard Webhooks envelope around each payload.
     *
     * @phpstan-impure
     */
    private function webhooks(): array
    {
        $webhooks = [];

        foreach ($this->webhooks?->events() ?? [] as $event => $class) {
            $operation = ['operationId' => $event];

            if (($summary = $this->summary(new ReflectionClass($class))) !== null) {
                $operation['summary'] = $summary;
            }

            $webhooks[$event] = ['post' => $operation + [
                'parameters' => [
                    ['name' => 'webhook-id', 'in' => 'header', 'required' => true, 'description' => 'The delivery\'s ID, the same on every retry.', 'schema' => ['type' => 'string']],
                    ['name' => 'webhook-timestamp', 'in' => 'header', 'required' => true, 'description' => 'When this attempt was sent, in Unix seconds.', 'schema' => ['type' => 'integer']],
                    ['name' => 'webhook-signature', 'in' => 'header', 'required' => true, 'description' => 'v1, then the base64 HMAC-SHA256 of "{webhook-id}.{webhook-timestamp}.{body}" with the endpoint\'s secret.', 'schema' => ['type' => 'string']],
                ],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'const' => $event],
                        'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                        'data' => $this->ref($class),
                    ],
                    'required' => ['type', 'timestamp', 'data'],
                ]]]],
                'responses' => ['2XX' => ['description' => 'Received. Any other status, or no answer within 15 seconds, is retried.']],
            ]];
        }

        return $webhooks;
    }

    /**
     * @phpstan-impure
     */
    private function operation(Route $route, string $method): array
    {
        $function = $route->reflectAction();
        // Without its version, so each version's client has the same method names.
        $name = $route->getVersion() === null ? $route->getName() : substr((string) $route->getName(), strlen($route->getVersion()) + 1);
        $operation = ['operationId' => $name ?: $this->operationId($route, $method, $function)];

        if (($summary = $this->summary($function)) !== null) {
            $operation['summary'] = $summary;
        }

        if ($function instanceof ReflectionMethod && ($tag = $this->tag($function->class)) !== null) {
            $operation['tags'] = [$tag];
        }

        $parameters = $this->pathParameters($route, $function);
        $responses = $this->successResponses($route, $function);
        $inputs = $this->inputClasses($function);

        if ($inputs !== []) {
            if (in_array($method, ['GET', 'DELETE', 'OPTIONS'], true)) {
                foreach ($inputs as $class) {
                    array_push($parameters, ...$this->queryParameters($class));
                }
            } else {
                $refs = array_map($this->ref(...), $inputs);
                $required = array_filter($inputs, fn (string $class) => (((array) $this->schemas[$this->schemaName($class)])['required'] ?? []) !== []);

                // Files travel in a multipart form; everything else as JSON.
                $files = array_filter($inputs, fn (string $class) => $this->hasFiles((array) $this->schemas[$this->schemaName($class)]));

                $operation['requestBody'] = [
                    'required' => $required !== [],
                    'content' => [($files === [] ? 'application/json' : 'multipart/form-data') => ['schema' => count($refs) === 1 ? $refs[0] : ['allOf' => $refs]]],
                ];
                $responses['400'] = $this->errorResponse('The request body is not valid JSON.', 'Problem');
            }

            $responses['422'] = $this->errorResponse('The given data was invalid.', 'ValidationProblem');
        }

        $middleware = $this->router->gatherMiddleware($route);

        // "scope:a,b" anywhere in the stack requires each scope listed.
        $scopes = array_values(array_unique(array_merge([], ...array_map(
            fn (string $item) => explode(',', substr($item, strlen(RequireScopes::class) + 1)),
            array_filter($middleware, fn (string $item) => str_starts_with($item, RequireScopes::class.':')),
        ))));

        if (in_array(Authenticate::class, $middleware, true)) {
            $this->usesBearerAuth = true;
            // OpenAPI lets a bearer scheme list what it requires, as roles.
            $operation['security'] = [['bearerAuth' => $scopes]];
            $responses['401'] = $this->errorResponse('The bearer token is missing or invalid.', 'Problem');
        }

        if ($scopes !== []) {
            $responses['401'] ??= $this->errorResponse('The request is not authenticated.', 'Problem');
            $responses['403'] = $this->errorResponse(count($scopes) === 1
                ? "The token lacks the $scopes[0] scope."
                : 'The token lacks one of these scopes: '.implode(', ', $scopes).'.', 'Problem');
        }

        $abilities = array_map(
            fn (string $item) => substr($item, strlen(Authorize::class) + 1),
            array_filter($middleware, fn (string $item) => str_starts_with($item, Authorize::class.':')),
        );

        if ($abilities !== []) {
            // The Gate answers 401 for guests, with or without the auth middleware.
            $responses['401'] ??= $this->errorResponse('The request is not authenticated.', 'Problem');
            $lacks = count($abilities) === 1
                ? 'the user lacks the '.reset($abilities).' ability.'
                : 'the user lacks one of these abilities: '.implode(', ', $abilities).'.';
            $responses['403'] = $this->errorResponse($scopes === [] ? ucfirst($lacks) : "The token lacks a scope, or $lacks", 'Problem');
        }

        if (in_array(IdentifyTenant::class, $middleware, true)) {
            $identify = $this->config->get('tenancy.identify', 'header');

            if ($identify === 'header') {
                $parameters[] = [
                    'name' => $this->config->get('tenancy.header', 'X-Tenant'),
                    'in' => 'header',
                    'required' => true,
                    'description' => 'The tenant the request acts for, such as "acme".',
                    'schema' => ['type' => 'string', 'minLength' => 1],
                ];
            }

            $responses['400'] ??= $this->errorResponse('The request names no tenant.', 'Problem');
            $responses['404'] ??= $this->errorResponse('The tenant was not found.', 'Problem');

            if (in_array(Authenticate::class, $middleware, true) && $identify !== 'claim') {
                $responses['403'] ??= $this->errorResponse('The user is not a member of this tenant.', 'Problem');
            }
        }

        foreach ($middleware as $item) {
            if (str_starts_with($item, Throttle::class.':')) {
                $responses['429'] = $this->errorResponse('Too many requests; wait the seconds in the Retry-After header.', 'Problem');
            }
        }

        foreach ($middleware as $item) {
            if (($item === Idempotency::class || str_starts_with($item, Idempotency::class.':')) && ! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                $parameters[] = [
                    'name' => Idempotency::HEADER,
                    'in' => 'header',
                    'required' => str_ends_with($item, ',required'),
                    'description' => 'A key unique to this write, such as a UUID. A retry with the same key gets the first response back instead of repeating the write.',
                    'schema' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                ];
                $responses['409'] = $this->errorResponse('A request with this Idempotency-Key is still running.', 'Problem');
                $responses['422'] ??= $this->errorResponse('The given data was invalid.', 'ValidationProblem');
            }
        }

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->getType() instanceof ReflectionNamedType && $parameter->getType()->getName() === Preconditions::class) {
                $responses['412'] = $this->errorResponse('The resource changed since the ETag in If-Match.', 'Problem');
                $responses['428'] = $this->errorResponse('The If-Match header is required.', 'Problem');
            }
        }

        foreach ($route->getErrors() as $status) {
            $responses[(string) $status] ??= $this->errorResponse($this->statusText($status), $status === 422 ? 'ValidationProblem' : 'Problem');
        }

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        $operation['responses'] = $responses;

        return $operation;
    }

    private function pathParameters(Route $route, ReflectionFunctionAbstract $function): array
    {
        preg_match_all('/\{(\w+)\??\}/', $route->uri, $matches);

        $types = [];

        foreach ($function->getParameters() as $parameter) {
            $types[$parameter->getName()] = $parameter->getType();
        }

        return array_map(function (string $name) use ($types, $route) {
            $type = $types[$name] ?? null;
            $schema = ['type' => $type instanceof ReflectionNamedType ? (self::SCALARS[$type->getName()] ?? 'string') : 'string'];

            if ($schema['type'] === 'string' && isset($route->getWheres()[$name])) {
                $schema['pattern'] = '^(?:'.$route->getWheres()[$name].')$';
            }

            return ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $schema];
        }, $matches[1]);
    }

    /**
     * @return list<class-string<Input>>
     */
    private function inputClasses(ReflectionFunctionAbstract $function): array
    {
        $classes = [];

        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Input::class)) {
                $classes[] = $type->getName();
            }
        }

        return $classes;
    }

    /**
     * @param  class-string<Input>  $class
     */
    private function queryParameters(string $class): array
    {
        $schema = (array) $this->schemas[$this->schemaName($class)];
        $required = $schema['required'] ?? [];
        $parameters = [];

        foreach ((array) $schema['properties'] as $name => $property) {
            $parameters[] = ['name' => $name, 'in' => 'query', 'required' => in_array($name, $required, true), 'schema' => $property];
        }

        return $parameters;
    }

    /**
     * Mirror Router::toResponse: null is 204, scalars are plain text, and
     * everything else is JSON, with the route's status when it sets one.
     */
    private function successResponses(Route $route, ReflectionFunctionAbstract $function): array
    {
        $type = $function->getReturnType();
        $name = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($name === 'void' || $name === 'null') {
            $status = $route->getStatus() ?? 204;

            return [(string) $status => ['description' => $this->statusText($status)]];
        }

        if ($name === \Generator::class) {
            $items = ($function->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type;
            $status = $route->getStatus() ?? 200;

            // Server-sent events. OpenAPI 3.1 can't describe each event's data, so it goes under an extension
            // named after 3.2's itemSchema, which can.
            return [(string) $status => ['description' => $this->statusText($status), 'content' => ['text/event-stream' => [
                'schema' => ['type' => 'string'],
                'x-item-schema' => $items === null ? new stdClass() : $this->itemSchema($items),
            ]]]];
        }

        if ($name !== null && is_a($name, Response::class, true)) {
            return ['default' => ['description' => 'The response the controller returns.']];
        }

        $status = $route->getStatus() ?? 200;
        $items = ($function->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type;
        $content = match (true) {
            $name === 'string' => ['text/plain' => ['schema' => ['type' => 'string']]],
            $name !== null && isset(self::SCALARS[$name]) => ['application/json' => ['schema' => ['type' => self::SCALARS[$name]]]],
            $name === Page::class => ['application/json' => ['schema' => $this->pageRef($items)]],
            $name === CursorPage::class => ['application/json' => ['schema' => $this->pageRef($items, CursorPage::class, CursorMeta::class)]],
            $name === 'array' && $items !== null => ['application/json' => ['schema' => ['type' => 'array', 'items' => $this->itemSchema($items)]]],
            $name !== null && (class_exists($name) || interface_exists($name)) => ['application/json' => ['schema' => $this->ref($name)]],
            default => ['application/json' => ['schema' => new stdClass()]],
        };

        return [(string) $status => ['description' => $this->statusText($status), 'content' => $content]];
    }

    private function statusText(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Response';
    }

    private function errorResponse(string $description, string $schema): array
    {
        $this->schemas[$schema] ??= self::ERROR_SCHEMAS[$schema];

        return [
            'description' => $description,
            'content' => ['application/problem+json' => ['schema' => ['$ref' => "#/components/schemas/$schema"]]],
        ];
    }

    /**
     * @param  class-string  $class
     */
    private function ref(string $class): array
    {
        return ['$ref' => '#/components/schemas/'.$this->schemaName($class)];
    }

    /**
     * Name a class's component after its short name, or its full name when
     * another class already has that short name, and build its schema once.
     *
     * @param  class-string  $class
     */
    private function schemaName(string $class): string
    {
        if (! isset($this->schemaNames[$class])) {
            $short = (new ReflectionClass($class))->getShortName();
            $name = in_array($short, $this->schemaNames, true) ? str_replace('\\', '.', $class) : $short;

            // Set the name before building, so self-referencing classes terminate.
            $this->schemaNames[$class] = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
            $this->schemas[$this->schemaNames[$class]] = $this->classSchema($class);
        }

        return $this->schemaNames[$class];
    }

    /**
     * Input classes are described by their constructor, which is what the
     * validator reads. Other classes are described by their public
     * properties, which is what Json writes.
     *
     * @param  class-string  $class
     */
    private function classSchema(string $class): array|stdClass
    {
        if (enum_exists($class)) {
            $enum = new ReflectionEnum($class);
            $backing = $enum->isBacked() ? (string) $enum->getBackingType() : null;

            return [
                'type' => $backing === 'int' ? 'integer' : 'string',
                'enum' => array_map(fn (UnitEnum $case) => $case instanceof BackedEnum ? $case->value : $case->name, $class::cases()),
            ];
        }

        $reflection = new ReflectionClass($class);

        if (is_subclass_of($class, Input::class)) {
            $members = $reflection->getConstructor()?->getParameters() ?? [];
        } elseif (is_a($class, JsonSerializable::class, true)) {
            return new stdClass();
        } else {
            $members = array_filter($reflection->getProperties(ReflectionProperty::IS_PUBLIC), fn (ReflectionProperty $property) => ! $property->isStatic());
        }

        $properties = [];
        $required = [];

        foreach ($members as $member) {
            $name = $this->names->for($member);
            $properties[$name] = $this->memberSchema($member);

            // Output always includes every public property, even when null,
            // except relations, which a query loads only when it names them.
            if ($member instanceof ReflectionProperty
                ? $member->getAttributes(Relation::class, ReflectionAttribute::IS_INSTANCEOF) === []
                : $this->isRequired($member)) {
                $required[] = $name;
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties ?: new stdClass()];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    private function isRequired(ReflectionParameter $parameter): bool
    {
        return $parameter->getAttributes(Required::class) !== []
            || (! $parameter->isDefaultValueAvailable() && ! ($parameter->getType()?->allowsNull() ?? true));
    }

    private function memberSchema(ReflectionParameter|ReflectionProperty $member): array|stdClass
    {
        $type = $member->getType();
        $isInput = $member instanceof ReflectionParameter;

        if (! $type instanceof ReflectionNamedType || $type->getName() === 'mixed') {
            return new stdClass();
        }

        $name = $type->getName();
        $schema = match (true) {
            isset(self::SCALARS[$name]) => ['type' => self::SCALARS[$name]],
            $name === 'array' => $this->arraySchema($member),
            $name === UploadedFile::class => ['type' => 'string', 'format' => 'binary'],
            is_a($name, DateTimeInterface::class, true) => $isInput
                ? ['type' => 'string', 'anyOf' => [['format' => 'date'], ['format' => 'date-time']]]
                : ['type' => 'string', 'format' => 'date-time'],
            class_exists($name) || interface_exists($name) => $this->ref($name),
            default => null,
        };

        if ($schema === null) {
            return new stdClass();
        }

        $schema = $this->applyRules($schema, $member, $name === 'array');

        if ($type->allowsNull()) {
            $schema = isset($schema['$ref'])
                ? ['anyOf' => [$schema, ['type' => 'null']]]
                : ['type' => [...(array) $schema['type'], 'null']] + $schema;
        }

        if ($isInput && $member->isDefaultValueAvailable()) {
            $default = $member->getDefaultValue();

            if ($default instanceof UnitEnum) {
                $schema['default'] = $default instanceof BackedEnum ? $default->value : $default->name;
            } elseif (! is_object($default)) {
                $schema['default'] = $default;
            }
        }

        return $schema;
    }

    /**
     * An untyped array may be a JSON list or object; #[ListOf] or a list
     * relation, such as #[HasMany], makes it a list of one type.
     */
    private function arraySchema(ReflectionParameter|ReflectionProperty $member): array
    {
        $items = ($member->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type
            ?? ($member->getAttributes(Relation::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null)?->newInstance()->listOf();

        if ($items === null) {
            return ['type' => ['array', 'object']];
        }

        return ['type' => 'array', 'items' => $this->itemSchema($items)];
    }

    /**
     * Whether an input schema has a file field, or a list of files.
     */
    private function hasFiles(array $schema): bool
    {
        foreach ((array) ($schema['properties'] ?? []) as $property) {
            $property = (array) $property;

            $items = (array) ($property['items'] ?? []);

            if (($property['format'] ?? null) === 'binary' || ($items['format'] ?? null) === 'binary') {
                return true;
            }
        }

        return false;
    }

    /**
     * The schema of one #[ListOf] item: a scalar type name or a class.
     *
     * @param  class-string|"int"|"float"|"string"|"bool"  $type
     */
    private function itemSchema(string $type): array
    {
        return match (true) {
            isset(self::SCALARS[$type]) => ['type' => self::SCALARS[$type]],
            $type === UploadedFile::class => ['type' => 'string', 'format' => 'binary'],
            // @phpstan-ignore argument.type (isset(self::SCALARS[...]) above leaves only class names; PHPStan can't narrow by it)
            default => $this->ref($type),
        };
    }

    /**
     * A Page or CursorPage of $items, as its own component named after
     * them, such as "ContactRowPage" or "ContactRowCursorPage", so each
     * kind of page gets a precise type.
     *
     * @param  class-string|"int"|"float"|"string"|"bool"|null  $items
     * @param  class-string  $page
     * @param  class-string  $metaClass
     */
    private function pageRef(?string $items, string $page = Page::class, string $metaClass = PageMeta::class): array
    {
        $suffix = (new ReflectionClass($page))->getShortName();
        $key = "\0$suffix<$items>";

        if (! isset($this->schemaNames[$key])) {
            $short = match (true) {
                $items === null => '',
                isset(self::SCALARS[$items]) => ucfirst($items),
                // @phpstan-ignore argument.type (isset(self::SCALARS[...]) above leaves only class names; PHPStan can't narrow by it)
                default => (new ReflectionClass($items))->getShortName(),
            };
            $name = in_array($short.$suffix, $this->schemaNames, true) ? str_replace('\\', '.', (string) $items).$suffix : $short.$suffix;
            $this->schemaNames[$key] = $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);

            $data = $this->names->for(new ReflectionProperty($page, 'data'));
            $meta = $this->names->for(new ReflectionProperty($page, 'meta'));
            $this->schemas[$name] = [
                'type' => 'object',
                'properties' => [
                    $data => ['type' => 'array', 'items' => $items === null ? new stdClass() : $this->itemSchema($items)],
                    $meta => $this->ref($metaClass),
                ],
                'required' => [$data, $meta],
            ];
        }

        return ['$ref' => "#/components/schemas/{$this->schemaNames[$key]}"];
    }

    /**
     * Translate the built-in rules into schema keywords. Custom rules can't
     * be described, so they're left out.
     */
    private function applyRules(array $schema, ReflectionParameter|ReflectionProperty $member, bool $isArray): array
    {
        if (! isset($schema['type'])) {
            return $schema;
        }

        foreach ($member->getAttributes(Rule::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $rule = $attribute->newInstance();

            if ($rule instanceof Length) {
                [$min, $max] = $isArray ? ['minItems', 'maxItems'] : ['minLength', 'maxLength'];

                if ($rule->min !== null) {
                    $schema[$min] = $rule->min;
                }

                if ($rule->max !== null) {
                    $schema[$max] = $rule->max;
                }
            } elseif ($rule instanceof Min) {
                $schema['minimum'] = $rule->min;
            } elseif ($rule instanceof Max) {
                $schema['maximum'] = $rule->max;
            } elseif ($rule instanceof Email) {
                $schema['format'] = 'email';
            } elseif ($rule instanceof Url) {
                $schema['format'] = 'uri';
            } elseif ($rule instanceof Pattern && ($pattern = $this->ecmaPattern($rule->pattern)) !== null) {
                $schema['pattern'] = $pattern;
            } elseif ($rule instanceof Sort) {
                $schema['pattern'] = $rule->pattern();
                $schema['description'] = 'Sort by '.implode(', ', array_keys($rule->columns)).'; put - in front of a key for descending, and separate several with commas, as in "-'.array_key_first($rule->columns).'".';
                // The TypeScript client types the keys.
                $schema['x-legaci-sort'] = array_keys($rule->columns);
            }
        }

        $filter = ($member->getAttributes(Filter::class)[0] ?? null)?->newInstance();

        if ($filter !== null && ($description = $filter->describe($isArray)) !== null) {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /**
     * Mark an operation deprecated when its route or its API version is,
     * with the earlier dates, and x-sunset for openapi:diff to read.
     *
     * @param  array{deprecated: ?int, sunset: ?int}|null  $lifecycle  Its API version's dates
     */
    private function deprecate(array $operation, Route $route, ?array $lifecycle): array
    {
        $own = $route->getDeprecation();
        $day = fn (?int $time) => $time === null ? null : gmdate('Y-m-d', $time);
        $since = array_filter([$own['since'] ?? null, $day($lifecycle['deprecated'] ?? null)]);

        if ($since === []) {
            return $operation;
        }

        $sunset = array_filter([$own['sunset'] ?? null, $day($lifecycle['sunset'] ?? null)]);
        $sunset = $sunset === [] ? null : min($sunset);
        $message = ($own === null ? 'This API version is deprecated' : 'Deprecated').' since '.min($since)
            .($sunset === null ? '' : ", and removed on $sunset").'.'
            .($own['link'] ?? null ? " See {$own['link']}." : ($own === null ? ' Move to a newer version.' : ''));

        $operation['deprecated'] = true;
        $operation['description'] = $message;

        if ($sunset !== null) {
            $operation['x-sunset'] = $sunset;
        }

        return $operation;
    }

    /**
     * Strip a PHP regex's delimiters: "/^\d+$/" becomes "^\d+$". Patterns
     * with flags have no flag-free equivalent in a schema, so they're left out.
     */
    private function ecmaPattern(string $pattern): ?string
    {
        $closing = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'][$pattern[0]] ?? $pattern[0];
        $end = strrpos($pattern, $closing);

        if ($end === false || $end === 0 || substr($pattern, $end + 1) !== '') {
            return null;
        }

        return substr($pattern, 1, $end - 1);
    }

    private function operationId(Route $route, string $method, ReflectionFunctionAbstract $function): string
    {
        if ($function instanceof ReflectionMethod) {
            $controller = lcfirst((string) preg_replace('/Controller$/', '', (new ReflectionClass($function->class))->getShortName()));

            return $function->getName() === '__invoke' ? $controller : $controller.ucfirst($function->getName());
        }

        $words = preg_split('/[^A-Za-z0-9]+/', $route->uri, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return strtolower($method).implode('', array_map('ucfirst', $words));
    }

    /**
     * The first paragraph of the action's doc comment, joined into one line.
     *
     * @param  ReflectionFunctionAbstract|ReflectionClass<object>  $function
     */
    private function summary(ReflectionFunctionAbstract|ReflectionClass $function): ?string
    {
        $words = [];

        foreach (preg_split('/\R/', (string) $function->getDocComment()) ?: [] as $line) {
            $line = trim($line, "/* \t");

            if ($line === '' && $words !== [] || str_starts_with($line, '@')) {
                break;
            }

            if ($line !== '') {
                $words[] = $line;
            }
        }

        return $words === [] ? null : implode(' ', $words);
    }

    /**
     * Tag operations with the module that owns the controller, or else its
     * feature folder: App\Users\UserController is "Users".
     */
    private function tag(string $class): ?string
    {
        if (($module = $this->modules?->owning($class)) !== null) {
            return $module->name();
        }

        $position = strrpos($class, '\\');

        if ($position === false) {
            return null;
        }

        $namespace = substr($class, 0, $position);

        return substr($namespace, (int) strrpos($namespace, '\\') + (str_contains($namespace, '\\') ? 1 : 0));
    }
}
