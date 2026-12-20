<?php

namespace Legaci\Testing;

use Legaci\Http\Request;
use Legaci\Http\EventStream;
use Legaci\Routing\Route;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks a response against the operation its request matched in the app's
 * OpenAPI document: the status must be documented, and the body must fit
 * that status's schema. Objects may hold only the fields their schema
 * lists, because the TypeScript client is generated from the same schema.
 */
final class Contract
{
    public function __construct(private array $document)
    {
    }

    /**
     * @return list<string> Each way the response breaks the contract, or none
     */
    public function check(Request $request, Response $response): array
    {
        $route = $request->attributes->get('_legaci_route');

        if (! $route instanceof Route) {
            return ['No route matched the request, so there is no operation to check against.'];
        }

        $path = preg_replace('/\{(\w+)\?\}/', '{$1}', $route->uri);
        $method = strtolower($request->getMethod());
        $operation = $this->document['paths'][$path][$method] ?? null;

        if ($operation === null) {
            return ["The document has no operation for $method $path."];
        }

        $status = (string) $response->getStatusCode();

        // A 304 to a GET means the client's copy is current; HTTP defines it for every GET.
        if ($status === '304' && $method === 'get' && (string) $response->getContent() === '') {
            return [];
        }
        $documented = $operation['responses'][$status] ?? null;

        if ($documented === null) {
            // An action that returns a Response documents only "default": anything goes.
            return isset($operation['responses']['default'])
                ? []
                : ["The operation documents no $status response; it documents ".implode(', ', array_keys($operation['responses'])).'.'];
        }

        $body = (string) $response->getContent();
        $content = $documented['content'] ?? [];

        if ($content === []) {
            return $body === '' ? [] : ["The $status response is documented without a body, but it has one."];
        }

        // The media type without parameters, such as "application/problem+json".
        $type = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0]));

        if (! isset($content[$type])) {
            // An action without a return type documents an empty JSON schema, which allows any body.
            return in_array([], array_column($content, 'schema'), true)
                ? []
                : ["The $status response is documented as ".implode(' or ', array_keys($content)).', but it was sent as '.($type ?: 'no content type').'.'];
        }

        if ($type === 'text/event-stream') {
            return $this->checkEvents($body, $content[$type]['x-item-schema'] ?? new stdClass());
        }

        if (! str_ends_with($type, 'json')) {
            return $this->validate($body, $content[$type]['schema'], 'body');
        }

        $data = json_decode($body);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return ["The $status response is sent as JSON, but its body isn't JSON."];
        }

        return $this->validate($data, $content[$type]['schema'], 'body');
    }

    /**
     * Each event's data is JSON that fits the schema of the stream's items,
     * and the stream didn't end in an error event, which stands in for the
     * 500 it couldn't send once the stream had started.
     *
     * @return list<string>
     */
    private function checkEvents(string $body, array|stdClass $schema): array
    {
        $errors = [];

        foreach (EventStream::parse($body) as $i => $event) {
            $data = json_decode($event['data']);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[] = "Event $i's data isn't JSON.";
            } elseif ($event['event'] === 'error') {
                $errors[] = "The stream ended with an error event: {$event['data']}";
            } else {
                array_push($errors, ...$this->validate($data, $schema, "event $i"));
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validate(mixed $value, array|stdClass $schema, string $at): array
    {
        $schema = (array) $schema;

        if (isset($schema['$ref'])) {
            return $this->validate($value, $this->resolve($schema['$ref']), $at);
        }

        if (isset($schema['anyOf'])) {
            $failures = [];

            foreach ($schema['anyOf'] as $branch) {
                if (($errors = $this->validate($value, $branch, $at)) === []) {
                    return [];
                }

                $failures[] = $errors;
            }

            // Report the branch of the value's own type, such as the object
            // branch of a nullable object, rather than "expected null".
            foreach ($failures as $errors) {
                if (! str_starts_with($errors[0], "$at: expected ")) {
                    return $errors;
                }
            }

            return $failures[0];
        }

        foreach ($schema['allOf'] ?? [] as $part) {
            if (($errors = $this->validate($value, $part, $at)) !== []) {
                return $errors;
            }
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return ["$at: ".json_encode($value).' is not one of '.json_encode($schema['enum']).'.'];
        }

        return isset($schema['type']) ? $this->validateTyped($value, $schema, $at) : [];
    }

    /**
     * @return list<string>
     */
    private function validateTyped(mixed $value, array $schema, string $at): array
    {
        $types = (array) $schema['type'];
        $type = $this->typeOf($value);

        if (! in_array($type, $types, true) && ! ($type === 'integer' && in_array('number', $types, true))) {
            return ["$at: expected ".implode(' or ', $types).", got $type."];
        }

        return match ($type) {
            'string' => $this->validateFormat($value, $schema['format'] ?? null, $at),
            'array' => array_merge(...array_map(
                fn (mixed $item, int|string $index) => isset($schema['items']) ? $this->validate($item, $schema['items'], "$at.$index") : [],
                $value,
                array_keys($value),
            )),
            'object' => $this->validateObject($value, $schema, $at),
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function validateObject(stdClass $value, array $schema, string $at): array
    {
        $properties = (array) ($schema['properties'] ?? []);
        $fields = get_object_vars($value);
        $errors = [];

        foreach ($schema['required'] ?? [] as $name) {
            if (! array_key_exists($name, $fields)) {
                $errors[] = "$at: missing the required field \"$name\".";
            }
        }

        foreach ($fields as $name => $item) {
            if (array_key_exists($name, $properties)) {
                array_push($errors, ...$this->validate($item, $properties[$name], "$at.$name"));
            } elseif (($schema['additionalProperties'] ?? null) === true) {
                continue;
            } elseif (isset($schema['additionalProperties'])) {
                array_push($errors, ...$this->validate($item, $schema['additionalProperties'], "$at.$name"));
            } elseif ($properties !== []) {
                $errors[] = "$at: \"$name\" isn't in the schema.";
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateFormat(string $value, ?string $format, string $at): array
    {
        $pattern = match ($format) {
            'date-time' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
            'date' => '/^\d{4}-\d{2}-\d{2}$/',
            default => null,
        };

        return $pattern === null || preg_match($pattern, $value) ? [] : ["$at: \"$value\" is not a $format."];
    }

    private function typeOf(mixed $value): string
    {
        return match (true) {
            is_string($value) => 'string',
            is_int($value), is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            is_array($value) => 'array',
            $value instanceof stdClass => 'object',
            default => 'null',
        };
    }

    private function resolve(string $ref): array|stdClass
    {
        return $this->document['components']['schemas'][substr($ref, strlen('#/components/schemas/'))] ?? [];
    }
}
