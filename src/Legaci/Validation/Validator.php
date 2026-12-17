<?php

namespace Legaci\Validation;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Legaci\Http\FieldNames;
use Legaci\Http\Input;
use Legaci\Validation\Rules\ListOf;
use Legaci\Validation\Rules\Rule;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Builds Input classes from request data. Each constructor parameter is
 * read by name, converted to its declared type, and checked against its
 * rule attributes. Every error is collected before failing, keyed by field
 * path such as "address.postcode" or "items.1.quantity".
 *
 * A parameter is required unless it is nullable or has a default. Numbers
 * and booleans sent as strings, as in query strings and forms, are
 * converted; any other type mismatch is an error. Unknown fields are ignored.
 * Fields are read by their JSON names, as set by FieldNames.
 */
class Validator
{
    public function __construct(protected FieldNames $names = new FieldNames())
    {
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     *
     * @throws ValidationException
     */
    public function make(string $class, array $data, string $path = ''): object
    {
        $arguments = [];
        $errors = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $key = $this->names->for($parameter);
            $field = $path === '' ? $key : "$path.$key";

            try {
                $arguments[$parameter->getName()] = $this->resolve($parameter, $data, $key, $field);
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new $class(...$arguments);
    }

    protected function resolve(ReflectionParameter $parameter, array $data, string $name, string $field): mixed
    {
        $type = $parameter->getType();
        $value = $data[$name] ?? null;

        if ($value === null) {
            return match (true) {
                array_key_exists($name, $data) && $type?->allowsNull() => null,
                $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
                $type === null || $type->allowsNull() => null,
                default => $this->fail($field, 'This field is required.'),
            };
        }

        if ($type !== null && ! $type instanceof ReflectionNamedType) {
            throw new LogicException("Input field [$field] must have a single type; union and intersection types are not supported.");
        }

        $itemType = ($parameter->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type;
        $value = $this->cast($type?->getName() ?? 'mixed', $value, $field, $itemType);

        $messages = [];

        foreach ($parameter->getAttributes(Rule::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            if (($message = $attribute->newInstance()->validate($value)) !== null) {
                $messages[] = $message;
            }
        }

        return $messages === [] ? $value : throw new ValidationException([$field => $messages]);
    }

    protected function cast(string $type, mixed $value, string $field, ?string $itemType = null): mixed
    {
        return match (true) {
            $type === 'mixed' => $value,
            $type === 'string' => is_string($value) ? $value : $this->fail($field, 'Must be a string.'),
            $type === 'int' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))
                ? (int) $value
                : $this->fail($field, 'Must be an integer.'),
            $type === 'float' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
                ? (float) $value
                : $this->fail($field, 'Must be a number.'),
            $type === 'bool' => match (true) {
                is_bool($value) => $value,
                in_array($value, [1, '1', 'true'], true) => true,
                in_array($value, [0, '0', 'false'], true) => false,
                default => $this->fail($field, 'Must be true or false.'),
            },
            $type === 'array' => $this->castArray($value, $field, $itemType),
            is_subclass_of($type, BackedEnum::class) => $this->castEnum($type, $value, $field),
            is_subclass_of($type, Input::class) => is_array($value)
                ? $this->make($type, $value, $field)
                : $this->fail($field, 'Must be an object.'),
            $type === DateTimeImmutable::class, $type === DateTimeInterface::class => $this->castDate($value, $field),
            default => throw new LogicException("Input field [$field] has unsupported type [$type]."),
        };
    }

    protected function castArray(mixed $value, string $field, ?string $itemType): array
    {
        if (! is_array($value) || ($itemType !== null && ! array_is_list($value))) {
            $this->fail($field, $itemType === null ? 'Must be an array.' : 'Must be a list.');
        }

        if ($itemType === null) {
            return $value;
        }

        $items = [];
        $errors = [];

        foreach ($value as $index => $item) {
            try {
                $items[] = $item === null
                    ? $this->fail("$field.$index", 'This field is required.')
                    : $this->cast($itemType, $item, "$field.$index");
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }

        return $errors === [] ? $items : throw new ValidationException($errors);
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    protected function castEnum(string $enum, mixed $value, string $field): BackedEnum
    {
        $backing = (string) (new ReflectionEnum($enum))->getBackingType();

        try {
            $case = $enum::tryFrom($this->cast($backing, $value, $field));
        } catch (ValidationException) {
            $case = null;
        }

        return $case ?? $this->fail($field, 'Must be one of: '.implode(', ', array_column($enum::cases(), 'value')).'.');
    }

    /**
     * Accept ISO 8601 dates and date-times, such as "2026-12-17" or
     * "2026-12-17T09:30:00Z", and reject impossible dates like "2026-02-30".
     */
    protected function castDate(mixed $value, string $field): DateTimeImmutable
    {
        $iso = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

        if (is_string($value) && preg_match($iso, $value)) {
            try {
                $date = new DateTimeImmutable($value);

                if ($date->format('Y-m-d') === substr($value, 0, 10)) {
                    return $date;
                }
            } catch (Exception) {
            }
        }

        $this->fail($field, 'Must be an ISO 8601 date, such as 2026-12-17 or 2026-12-17T09:30:00Z.');
    }

    protected function fail(string $field, string $message): never
    {
        throw new ValidationException([$field => [$message]]);
    }
}
