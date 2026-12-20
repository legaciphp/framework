<?php

namespace Legaci\Database;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Legaci\Http\FieldNames;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Builds objects from database rows through their constructors. Parameter
 * $createdAt reads column "createdAt" or "created_at", converted to the
 * parameter's type: numbers, booleans stored as 0 or 1, dates, backed enums,
 * and arrays stored as JSON. Columns no parameter asks for are ignored.
 */
class RowMapper
{
    /** @var array<class-string, list<array{parameter: ReflectionParameter, columns: list<string>, type: ?string, nullable: bool}>> */
    protected array $fields = [];

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $row
     * @return T
     */
    public function map(string $class, array $row): object
    {
        $arguments = [];

        foreach ($this->fields[$class] ??= $this->describe($class) as $field) {
            $parameter = $field['parameter'];
            $column = null;

            foreach ($field['columns'] as $candidate) {
                if (array_key_exists($candidate, $row)) {
                    $column = $candidate;
                    break;
                }
            }

            if ($column === null) {
                if ($parameter->isDefaultValueAvailable()) {
                    continue;
                }

                if ($field['nullable']) {
                    $arguments[$parameter->getName()] = null;
                    continue;
                }

                throw new LogicException(sprintf('Cannot build [%s]: the row has no [%s] column.', $class, end($field['columns'])));
            }

            $value = $row[$column];
            $arguments[$parameter->getName()] = $value === null ? null : $this->cast($field['type'], $value, "$class::\${$parameter->getName()}");
        }

        return new $class(...$arguments);
    }

    /**
     * @param  class-string  $class
     * @return list<array{parameter: ReflectionParameter, columns: list<string>, type: ?string, nullable: bool}>
     */
    protected function describe(string $class): array
    {
        $fields = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            if ($type !== null && ! $type instanceof ReflectionNamedType) {
                throw new LogicException("Row field [$class::\${$parameter->getName()}] must have a single type.");
            }

            $name = $parameter->getName();

            $fields[] = [
                'parameter' => $parameter,
                'columns' => array_values(array_unique([$name, FieldNames::snake($name)])),
                'type' => $type?->getName(),
                'nullable' => $type === null || $type->allowsNull(),
            ];
        }

        return $fields;
    }

    protected function cast(?string $type, mixed $value, string $field): mixed
    {
        return match (true) {
            $type === null, $type === 'mixed' => $value,
            $type === 'string' => (string) $value,
            $type === 'int' => (int) $value,
            $type === 'float' => (float) $value,
            $type === 'bool' => (bool) $value,
            $type === 'array' => is_array($value) ? $value : json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            is_subclass_of($type, BackedEnum::class) => $type::from((string) (new ReflectionEnum($type))->getBackingType() === 'int' ? (int) $value : (string) $value),
            $type === DateTimeImmutable::class, $type === DateTimeInterface::class => new DateTimeImmutable($value),
            default => throw new LogicException("Row field [$field] has unsupported type [$type]."),
        };
    }
}
