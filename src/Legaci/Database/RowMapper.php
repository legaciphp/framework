<?php

namespace Legaci\Database;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Legaci\Database\Attributes\Relation;
use Legaci\Http\FieldNames;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Builds objects from database rows through their constructors. Parameter
 * $createdAt reads column "createdAt" or "created_at", converted to the
 * parameter's type: numbers, booleans stored as 0 or 1, dates, backed enums,
 * and arrays stored as JSON. Columns no parameter asks for are ignored.
 *
 * A parameter with a relation attribute, such as #[BelongsTo], is filled
 * from $relations instead, which Connection::mapRows() loads. A relation
 * not in $relations is left unset, so JSON leaves it out; building the
 * object then skips its constructor and sets its promoted properties.
 */
class RowMapper
{
    /** @var array<class-string, list<array{parameter: ReflectionParameter, columns: list<string>, type: ?string, nullable: bool, relation: ?Relation}>> */
    protected array $fields = [];

    /** @var array<class-string, array<string, array{Relation, ReflectionParameter, class-string}>> */
    protected array $relations = [];

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $relations  Each relation parameter's loaded value, by name
     * @return T
     */
    public function map(string $class, array $row, array $relations = []): object
    {
        $arguments = [];
        $unloaded = false;

        foreach ($this->fields[$class] ??= $this->describe($class) as $field) {
            $parameter = $field['parameter'];

            if ($field['relation'] !== null) {
                $name = $parameter->getName();

                if (! array_key_exists($name, $relations)) {
                    $unloaded = true;
                    continue;
                }

                if ($relations[$name] === null && ! $field['nullable']) {
                    throw new LogicException("Cannot build [$class]: no row was found for its relation [\$$name]; make the parameter nullable if it may be missing.");
                }

                $arguments[$name] = $relations[$name];
                continue;
            }

            $column = null;

            foreach ($field['columns'] as $candidate) {
                if (array_key_exists($candidate, $row)) {
                    $column = $candidate;
                    break;
                }
            }

            if ($column === null) {
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[$parameter->getName()] = $parameter->getDefaultValue();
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

        if (! $unloaded) {
            return new $class(...$arguments);
        }

        foreach ($this->fields[$class] as $field) {
            if (! $field['parameter']->isPromoted()) {
                throw new LogicException("Cannot build [$class] without some relations: its constructor parameter [\${$field['parameter']->getName()}] must be a promoted property, since the constructor doesn't run.");
            }
        }

        $object = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        // Set from the class's own scope, which readonly and private properties need.
        (function (array $values): void {
            foreach ($values as $property => $value) {
                $this->{$property} = $value;
            }
        })->call($object, $arguments);

        return $object;
    }

    /**
     * The relation parameters of $class, by name, with the class each builds.
     *
     * @param  class-string  $class
     * @return array<string, array{Relation, ReflectionParameter, class-string}>
     */
    public function relations(string $class): array
    {
        if (isset($this->relations[$class])) {
            return $this->relations[$class];
        }

        $relations = [];

        foreach ($this->fields[$class] ??= $this->describe($class) as $field) {
            if ($field['relation'] !== null) {
                $relations[$field['parameter']->getName()] = [$field['relation'], $field['parameter'], $field['relation']->related($field['parameter'])];
            }
        }

        return $this->relations[$class] = $relations;
    }

    /**
     * @param  class-string  $class
     * @return list<array{parameter: ReflectionParameter, columns: list<string>, type: ?string, nullable: bool, relation: ?Relation}>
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
            $relation = ($parameter->getAttributes(Relation::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null)?->newInstance();

            if ($relation?->listOf() !== null && $type?->getName() !== 'array') {
                throw new LogicException("List relation [$class::\$$name] must be typed array.");
            }

            $fields[] = [
                'parameter' => $parameter,
                'columns' => array_values(array_unique([$name, FieldNames::snake($name)])),
                'type' => $type?->getName(),
                'nullable' => $type === null || $type->allowsNull(),
                'relation' => $relation,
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
