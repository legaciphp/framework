<?php

namespace Legaci\Http;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use UnitEnum;

/**
 * Converts what a controller returns into JSON-ready data. Output classes
 * need no base class: an object becomes its public properties, named by
 * FieldNames, a backed enum its value, and a date an ISO 8601 string, all
 * the way down. Array keys and dynamic properties, such as on stdClass, are
 * data and keep their names.
 */
final class Json
{
    /** @var array<class-string, array<string, string>> Declared public property names to JSON names, per class. */
    private array $fieldNames = [];

    public function __construct(private FieldNames $names = new FieldNames())
    {
    }

    public function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof JsonSerializable => $this->normalize($value->jsonSerialize()),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            is_array($value) => array_map($this->normalize(...), $value),
            is_object($value) => $this->normalizeObject($value),
            default => $value,
        };
    }

    /**
     * An object stays a JSON object even with no properties.
     */
    private function normalizeObject(object $value): array|stdClass
    {
        $names = $this->fieldNames[$value::class] ??= $this->describe($value);
        $data = [];

        // From this scope, get_object_vars() returns the public, initialized
        // properties; dynamic ones aren't in $names and keep their own names.
        foreach (get_object_vars($value) as $property => $item) {
            $data[$names[$property] ?? $property] = $this->normalize($item);
        }

        return $data === [] ? new stdClass() : $data;
    }

    /**
     * @return array<string, string>
     */
    private function describe(object $value): array
    {
        $names = [];

        foreach ((new ReflectionClass($value))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic()) {
                $names[$property->getName()] = $this->names->for($property);
            }
        }

        return $names;
    }
}
