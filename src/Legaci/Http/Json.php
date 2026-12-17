<?php

namespace Legaci\Http;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use ReflectionObject;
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
        $data = [];

        foreach ((new ReflectionObject($value))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || ! $property->isInitialized($value)) {
                continue;
            }

            $name = $property->isDefault() ? $this->names->for($property) : $property->getName();
            $data[$name] = $this->normalize($property->getValue($value));
        }

        return $data === [] ? new stdClass() : $data;
    }
}
