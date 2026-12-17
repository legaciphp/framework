<?php

namespace Legaci\Http;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use stdClass;
use UnitEnum;

/**
 * Converts what a controller returns into JSON-ready data. Output classes
 * need no base class: an object becomes its public properties, a backed
 * enum its value, and a date an ISO 8601 string, all the way down.
 */
final class Json
{
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof JsonSerializable => self::normalize($value->jsonSerialize()),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            is_array($value) => array_map(self::normalize(...), $value),
            is_object($value) => self::normalizeObject($value),
            default => $value,
        };
    }

    /**
     * An object stays a JSON object even with no properties.
     */
    private static function normalizeObject(object $value): array|stdClass
    {
        $properties = self::normalize(get_object_vars($value));

        return $properties === [] ? new stdClass() : $properties;
    }
}
