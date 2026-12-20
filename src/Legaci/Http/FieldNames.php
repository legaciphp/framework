<?php

namespace Legaci\Http;

use InvalidArgumentException;
use ReflectionParameter;
use ReflectionProperty;

/**
 * Maps PHP property names to JSON field names for input and output classes,
 * set app-wide by config('app.field_case'): null keeps names as declared,
 * and "snake" turns $deliverOn into "deliver_on". #[Field] overrides one field.
 */
final class FieldNames
{
    public function __construct(private ?string $case = null)
    {
        if (! in_array($case, [null, 'snake'], true)) {
            throw new InvalidArgumentException("Unsupported field case [$case]; use \"snake\" or null.");
        }
    }

    public function for(ReflectionParameter|ReflectionProperty $member): string
    {
        $field = $member->getAttributes(Field::class)[0] ?? null;

        if ($field !== null) {
            return $field->newInstance()->name;
        }

        return $this->case === 'snake' ? self::snake($member->getName()) : $member->getName();
    }

    /**
     * "deliverOn" becomes "deliver_on", "userID" becomes "user_id", and
     * "HTMLParser" becomes "html_parser".
     */
    public static function snake(string $name): string
    {
        return strtolower((string) preg_replace(['/([a-z\d])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', $name));
    }
}
