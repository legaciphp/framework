<?php

namespace Legaci\OpenApi;

/**
 * Compares two OpenAPI documents, such as the one clients were built from
 * and the app's own now, and says which changes can break those clients.
 *
 * A request may accept more than before, but not less: a new required
 * field, a removed enum value, or a tighter limit breaks clients that
 * send what used to work. A response may promise less than before, but
 * not more: a removed field, a field that may now be null or missing, or
 * a new enum value breaks clients that read it. Removing a route breaks
 * clients, unless it was deprecated with a sunset date that has passed.
 */
final class Diff
{
    private const METHODS = ['get', 'put', 'post', 'delete', 'patch', 'options', 'head'];

    /** @var list<Change> */
    private array $changes = [];

    private array $old = [];

    private array $new = [];

    private string $operation = '';

    /** @var array<string, true> Pairs of named schemas compared already, so recursive schemas end. */
    private array $seen = [];

    /**
     * @param  string  $today  The date sunsets are checked against, as YYYY-MM-DD
     * @return list<Change>
     */
    public function compare(array $old, array $new, ?string $today = null): array
    {
        [$this->old, $this->new, $this->changes, $this->seen] = [$old, $new, [], []];
        $today ??= gmdate('Y-m-d');
        $oldOperations = $this->operations($old);
        $newOperations = $this->operations($new);

        foreach ($oldOperations as $key => [$label, $operation]) {
            $this->operation = $label;

            if (! isset($newOperations[$key])) {
                $sunset = $operation['x-sunset'] ?? null;

                match (true) {
                    $sunset !== null && $sunset <= $today => $this->add(Change::SUNSET, '', "Removed after its sunset on $sunset."),
                    ! empty($operation['deprecated']) => $this->add(Change::BREAKING, '', 'Removed while deprecated, but before '.($sunset === null ? 'any sunset date.' : "its sunset on $sunset.")),
                    default => $this->add(Change::BREAKING, '', 'Removed.'),
                };

                continue;
            }

            $this->operation = $newOperations[$key][0];
            $this->compareOperation($operation, $newOperations[$key][1]);
        }

        foreach (array_diff_key($newOperations, $oldOperations) as [$label]) {
            $this->operation = $label;
            $this->add(Change::COMPATIBLE, '', 'Added.');
        }

        return $this->changes;
    }

    /**
     * Each operation by its method and path, with path parameters unnamed,
     * so renaming {id} to {note} is the same route.
     *
     * @return array<string, array{string, array}>
     */
    private function operations(array $document): array
    {
        $operations = [];

        foreach ((array) ($document['paths'] ?? []) as $path => $item) {
            foreach (self::METHODS as $method) {
                if (isset($item[$method])) {
                    $operations[$method.' '.preg_replace('/\{[^}]*\}/', '{}', (string) $path)] = [strtoupper($method)." $path", (array) $item[$method]];
                }
            }
        }

        return $operations;
    }

    private function compareOperation(array $old, array $new): void
    {
        // Each operation reports the changes in schemas it shares with others.
        $this->seen = [];

        if (empty($old['deprecated']) && ! empty($new['deprecated'])) {
            $this->add(Change::COMPATIBLE, '', 'Deprecated'.(isset($new['x-sunset']) ? ", with a sunset on {$new['x-sunset']}." : '.'));
        }

        $this->compareSecurity($old['security'] ?? null, $new['security'] ?? null);
        $this->compareParameters($old, $new);
        $this->compareBody($old['requestBody'] ?? null, $new['requestBody'] ?? null);
        $this->compareResponses((array) ($old['responses'] ?? []), (array) ($new['responses'] ?? []));
    }

    private function compareSecurity(?array $old, ?array $new): void
    {
        if ($new === null || $new === []) {
            return;
        }

        if ($old === null || $old === []) {
            $this->add(Change::BREAKING, '', 'Now requires authentication.');

            return;
        }

        $scopes = fn (array $security) => array_merge([], ...array_map(fn ($requirement) => array_merge([], ...array_values((array) $requirement)), $security));

        foreach (array_diff($scopes($new), $scopes($old)) as $scope) {
            $this->add(Change::BREAKING, '', "Now requires the $scope scope.");
        }
    }

    private function compareParameters(array $old, array $new): void
    {
        $index = function (array $operation): array {
            $parameters = [];

            foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                $parameter = (array) $parameter;
                // Header names ignore case; path parameters are matched by position, through the path.
                $name = match ($parameter['in']) {
                    'header' => strtolower($parameter['name']),
                    'path' => '{}'.count(array_filter(array_keys($parameters), fn ($key) => str_starts_with($key, 'path '))),
                    default => $parameter['name'],
                };
                $parameters["{$parameter['in']} $name"] = $parameter;
            }

            return $parameters;
        };

        $oldParameters = $index($old);
        $newParameters = $index($new);

        foreach ($newParameters as $key => $parameter) {
            $where = "{$parameter['in']} parameter {$parameter['name']}";
            $required = ! empty($parameter['required']);

            if (! isset($oldParameters[$key])) {
                $this->add($required ? Change::BREAKING : Change::COMPATIBLE, $where, $required ? 'New and required.' : 'Added.');

                continue;
            }

            if ($required && empty($oldParameters[$key]['required'])) {
                $this->add(Change::BREAKING, $where, 'Now required.');
            }

            $this->compareSchema((array) ($oldParameters[$key]['schema'] ?? []), (array) ($parameter['schema'] ?? []), 'request', $where);
        }

        foreach (array_diff_key($oldParameters, $newParameters) as $parameter) {
            $this->add(Change::COMPATIBLE, "{$parameter['in']} parameter {$parameter['name']}", 'Removed; clients that send it are ignored.');
        }
    }

    private function compareBody(?array $old, ?array $new): void
    {
        if ($new === null) {
            if ($old !== null) {
                $this->add(Change::COMPATIBLE, 'request body', 'Removed; clients that send one are ignored.');
            }

            return;
        }

        $required = ! empty($new['required']);

        if ($old === null) {
            $this->add($required ? Change::BREAKING : Change::COMPATIBLE, 'request body', $required ? 'New and required.' : 'Added.');

            return;
        }

        if ($required && empty($old['required'])) {
            $this->add(Change::BREAKING, 'request body', 'Now required.');
        }

        $this->compareContent((array) ($old['content'] ?? []), (array) ($new['content'] ?? []), 'request', 'request body');
    }

    private function compareResponses(array $old, array $new): void
    {
        $successes = fn (array $responses) => array_values(array_filter(array_map('strval', array_keys($responses)), fn (string $status) => $status[0] === '2'));
        $oldSuccesses = $successes($old);
        $newSuccesses = $successes($new);

        foreach ($oldSuccesses as $status) {
            if (! isset($new[$status])) {
                $this->add(Change::BREAKING, "response $status", $newSuccesses === [] ? 'Gone.' : 'Answers '.implode(' or ', $newSuccesses).' instead.');

                continue;
            }

            $this->compareContent((array) ($old[$status]['content'] ?? []), (array) ($new[$status]['content'] ?? []), 'response', "response $status");
        }

        foreach (array_diff(array_map('strval', array_keys($new)), array_map('strval', array_keys($old)), $newSuccesses) as $status) {
            $this->add(Change::COMPATIBLE, '', "Can now answer $status.");
        }
    }

    /**
     * @param  'request'|'response'  $direction
     */
    private function compareContent(array $old, array $new, string $direction, string $where): void
    {
        if ($old === []) {
            if ($new !== [] && $direction === 'response') {
                $this->add(Change::COMPATIBLE, $where, 'Now has a body.');
            }

            return;
        }

        $type = (string) array_key_first($old);

        if (! isset($new[$type])) {
            $this->add(Change::BREAKING, $where, $new === [] ? "No longer $type; now empty." : "Now ".array_key_first($new)." instead of $type.");

            return;
        }

        $this->compareSchema((array) ($old[$type]['schema'] ?? []), (array) ($new[$type]['schema'] ?? []), $direction, "$where:");
    }

    /**
     * @param  'request'|'response'  $direction
     */
    private function compareSchema(array $old, array $new, string $direction, string $where): void
    {
        [$old, $oldNull] = $this->normalize($old);
        [$new, $newNull] = $this->normalize($new);

        if (isset($old['$ref']) || isset($new['$ref'])) {
            $pair = ($old['$ref'] ?? '').'|'.($new['$ref'] ?? '').'|'.$direction;

            // A schema that contains itself, such as a note's replies, was compared already.
            if (isset($this->seen[$pair])) {
                return;
            }

            $this->seen[$pair] = true;
            $old = $this->normalize($this->resolve($old, $this->old))[0];
            $new = $this->normalize($this->resolve($new, $this->new))[0];
        }

        $request = $direction === 'request';
        $field = rtrim($where, ':');

        if ($request && $oldNull && ! $newNull) {
            $this->add(Change::BREAKING, $field, 'No longer accepts null.');
        } elseif (! $request && ! $oldNull && $newNull) {
            $this->add(Change::BREAKING, $field, 'Can now be null.');
        }

        if (isset($old['allOf']) || isset($new['allOf']) || isset($old['anyOf']) || isset($new['anyOf'])) {
            $this->compareComposed($old, $new, $direction, $where, $field);

            return;
        }

        $this->compareTypes((array) ($old['type'] ?? []), (array) ($new['type'] ?? []), $request, $field);
        $this->compareEnums($old['enum'] ?? null, $new['enum'] ?? null, $request, $field);

        if (! $request && ($old['format'] ?? null) !== ($new['format'] ?? null) && isset($old['format'])) {
            $this->add(Change::BREAKING, $field, 'Format changed from '.$old['format'].' to '.($new['format'] ?? 'none').'.');
        }

        if ($request) {
            $this->compareLimits($old, $new, $field);
        }

        if (isset($old['properties']) || isset($new['properties'])) {
            $this->compareProperties($old, $new, $direction, $where);
        }

        if (isset($old['items'], $new['items'])) {
            $this->compareSchema((array) $old['items'], (array) $new['items'], $direction, $this->child($where, '[]'));
        }
    }

    /**
     * A schema with null split out: its non-null form, and whether it allows null.
     *
     * @return array{array, bool}
     */
    private function normalize(array $schema): array
    {
        $nullable = false;

        if (isset($schema['type']) && is_array($schema['type']) && in_array('null', $schema['type'], true)) {
            $nullable = true;
            $schema['type'] = array_values(array_diff($schema['type'], ['null']));
        }

        if (isset($schema['anyOf']) && ! isset($schema['type'])) {
            $others = array_values(array_filter((array) $schema['anyOf'], fn ($option) => (array) $option !== ['type' => 'null']));

            if (count($others) < count($schema['anyOf'])) {
                $nullable = true;
                $schema = count($others) === 1 ? (array) $others[0] + array_diff_key($schema, ['anyOf' => 1]) : ['anyOf' => $others] + $schema;
            }
        }

        // An input date's anyOf only lists its formats; the type says it's a string.
        if (isset($schema['type'], $schema['anyOf'])) {
            unset($schema['anyOf']);
        }

        return [$schema, $nullable];
    }

    private function resolve(array $schema, array $document): array
    {
        if (! isset($schema['$ref'])) {
            return $schema;
        }

        $name = substr((string) $schema['$ref'], strlen('#/components/schemas/'));

        return (array) ($document['components']['schemas'][$name] ?? []);
    }

    /**
     * @param  'request'|'response'  $direction
     */
    private function compareComposed(array $old, array $new, string $direction, string $where, string $field): void
    {
        $key = isset($old['allOf']) ? 'allOf' : 'anyOf';

        if (isset($new[$key]) && count((array) $new[$key]) === count((array) ($old[$key] ?? []))) {
            foreach (array_values((array) $old[$key]) as $i => $part) {
                $this->compareSchema((array) $part, (array) array_values((array) $new[$key])[$i], $direction, $where);
            }

            return;
        }

        if (json_encode($old) !== json_encode($new)) {
            $this->add(Change::BREAKING, $field, 'Changed in a way the diff can\'t check; review it by hand.');
        }
    }

    private function compareTypes(array $old, array $new, bool $request, string $field): void
    {
        if ($old === [] || $new === []) {
            if ($old !== $new && $request && $new !== []) {
                $this->add(Change::BREAKING, $field, 'Now only accepts '.implode(' or ', $new).'.');
            } elseif ($old !== $new && ! $request && $old !== []) {
                $this->add(Change::BREAKING, $field, 'Type is no longer '.implode(' or ', $old).'.');
            }

            return;
        }

        // Every integer is a number.
        $covers = fn (array $types, string $type) => in_array($type, $types, true) || ($type === 'integer' && in_array('number', $types, true));
        [$narrow, $wide] = $request ? [$new, $old] : [$old, $new];

        $missing = array_values(array_filter($wide, fn (string $type) => ! $covers($narrow, $type)));

        if ($missing !== []) {
            $this->add(Change::BREAKING, $field, 'Type changed from '.implode(' or ', $old).' to '.implode(' or ', $new).'.');
        }
    }

    private function compareEnums(?array $old, ?array $new, bool $request, string $field): void
    {
        if ($old === $new) {
            return;
        }

        $list = fn (array $values) => implode(', ', array_map(fn ($value) => json_encode($value), $values));

        if ($request) {
            $removed = $new === null ? [] : ($old === null ? null : array_values(array_diff($old, $new)));

            if ($removed === null) {
                $this->add(Change::BREAKING, $field, 'Now only accepts '.$list($new).'.');
            } elseif ($removed !== []) {
                $this->add(Change::BREAKING, $field, 'No longer accepts '.$list($removed).'.');
            }

            if ($old !== null && $new !== null && ($added = array_values(array_diff($new, $old))) !== []) {
                $this->add(Change::COMPATIBLE, $field, 'Also accepts '.$list($added).'.');
            }

            return;
        }

        $added = $old === null ? [] : ($new === null ? null : array_values(array_diff($new, $old)));

        if ($added === null) {
            $this->add(Change::BREAKING, $field, 'Is no longer limited to '.$list($old).'.');
        } elseif ($added !== []) {
            $this->add(Change::BREAKING, $field, 'Can now be '.$list($added).', which clients may not handle.');
        }
    }

    private function compareLimits(array $old, array $new, string $field): void
    {
        foreach (['maximum', 'maxLength', 'maxItems'] as $key) {
            if (isset($new[$key]) && (! isset($old[$key]) || $new[$key] < $old[$key])) {
                $this->add(Change::BREAKING, $field, "$key is now {$new[$key]}".(isset($old[$key]) ? ", down from {$old[$key]}." : '.'));
            }
        }

        foreach (['minimum', 'minLength', 'minItems'] as $key) {
            if (isset($new[$key]) && (! isset($old[$key]) || $new[$key] > $old[$key])) {
                $this->add(Change::BREAKING, $field, "$key is now {$new[$key]}".(isset($old[$key]) ? ", up from {$old[$key]}." : '.'));
            }
        }

        if (isset($old['x-legaci-sort'], $new['x-legaci-sort'])) {
            if (($removed = array_values(array_diff($old['x-legaci-sort'], $new['x-legaci-sort']))) !== []) {
                $this->add(Change::BREAKING, $field, 'Can no longer sort by '.implode(', ', $removed).'.');
            }
        } elseif (isset($new['pattern']) && ($old['pattern'] ?? null) !== $new['pattern']) {
            $this->add(Change::BREAKING, $field, 'Now must match '.$new['pattern'].'.');
        }

        if (array_key_exists('default', $old) && array_key_exists('default', $new) && $old['default'] !== $new['default']) {
            $this->add(Change::COMPATIBLE, $field, 'Default changed from '.json_encode($old['default']).' to '.json_encode($new['default']).', so clients that leave it out get different results.');
        }
    }

    /**
     * @param  'request'|'response'  $direction
     */
    private function compareProperties(array $old, array $new, string $direction, string $where): void
    {
        $oldProperties = (array) ($old['properties'] ?? []);
        $newProperties = (array) ($new['properties'] ?? []);
        $oldRequired = (array) ($old['required'] ?? []);
        $newRequired = (array) ($new['required'] ?? []);

        foreach ($newProperties as $name => $schema) {
            $name = (string) $name;
            $field = $this->child($where, $name);

            if (! array_key_exists($name, $oldProperties)) {
                $required = $direction === 'request' && in_array($name, $newRequired, true);
                $this->add($required ? Change::BREAKING : Change::COMPATIBLE, $field, $required ? 'New and required.' : 'Added.');

                continue;
            }

            if ($direction === 'request' && in_array($name, $newRequired, true) && ! in_array($name, $oldRequired, true)) {
                $this->add(Change::BREAKING, $field, 'Now required.');
            } elseif ($direction === 'response' && in_array($name, $oldRequired, true) && ! in_array($name, $newRequired, true)) {
                $this->add(Change::BREAKING, $field, 'May now be missing.');
            }

            $this->compareSchema((array) $oldProperties[$name], (array) $schema, $direction, $field);
        }

        foreach (array_diff_key($oldProperties, $newProperties) as $name => $schema) {
            $direction === 'request'
                ? $this->add(Change::COMPATIBLE, $this->child($where, (string) $name), 'Removed; clients that send it are ignored.')
                : $this->add(Change::BREAKING, $this->child($where, (string) $name), 'Removed.');
        }
    }

    private function child(string $where, string $name): string
    {
        if (str_ends_with($where, ':')) {
            return "$where $name";
        }

        return $name === '[]' ? $where.'[]' : "$where.$name";
    }

    /**
     * @param  Change::BREAKING|Change::SUNSET|Change::COMPATIBLE  $kind
     */
    private function add(string $kind, string $where, string $message): void
    {
        $this->changes[] = new Change($kind, $this->operation, $where, $message);
    }
}
