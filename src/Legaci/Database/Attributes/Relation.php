<?php

namespace Legaci\Database\Attributes;

use InvalidArgumentException;
use Legaci\Database\Connection;
use LogicException;
use ReflectionParameter;

/**
 * A constructor parameter filled from related rows rather than a column,
 * when a query names it with with(). Connection loads each named relation
 * with one query for all the rows at once, so a list of notes with their
 * authors takes two queries however long the list is.
 */
abstract class Relation
{
    /**
     * The class of the related objects, given the parameter this is on.
     *
     * @return class-string
     */
    abstract public function related(ReflectionParameter $parameter): string;

    /**
     * The class each item of a list relation is, for OpenAPI; null for a
     * relation to a single object.
     *
     * @return class-string|null
     */
    public function listOf(): ?string
    {
        return null;
    }

    /**
     * The relation's value for each of $rows, in their order.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  class-string  $related
     * @param  list<string>  $with  The related objects' own relations to load
     * @return list<mixed>
     */
    abstract public function load(Connection $db, array $rows, ReflectionParameter $parameter, string $related, array $with = []): array;

    /**
     * $column's value in each row, refusing rows that weren't selected with it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<mixed>
     */
    protected function column(array $rows, string $column, ReflectionParameter $parameter): array
    {
        return array_map(function (array $row) use ($column, $parameter) {
            if (! array_key_exists($column, $row)) {
                $class = $parameter->getDeclaringClass()?->getName();

                throw new LogicException("Select the [$column] column to load [$class::\${$parameter->getName()}].");
            }

            return $row[$column];
        }, $rows);
    }

    /**
     * The distinct non-null values in $keys, to bind in an "in" list.
     *
     * @param  list<mixed>  $keys
     * @return list<mixed>
     */
    protected function distinct(array $keys): array
    {
        $distinct = [];

        foreach ($keys as $key) {
            if ($key !== null) {
                $distinct[(string) $key] = $key;
            }
        }

        return array_values($distinct);
    }

    /**
     * "in (?, ?, ?)" for $count values.
     */
    protected function in(int $count): string
    {
        return 'in ('.implode(', ', array_fill(0, $count, '?')).')';
    }

    /**
     * An "order by" for $orderBy, a column with an optional "asc" or "desc",
     * on $table's alias.
     */
    protected function order(Connection $db, ?string $orderBy, string $alias): string
    {
        if ($orderBy === null) {
            return '';
        }

        if (! preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\s+(asc|desc))?$/i', trim($orderBy), $match)) {
            throw new InvalidArgumentException("Order a relation by a column with an optional asc or desc, not [$orderBy].");
        }

        return ' order by '.$db->quote("$alias.$match[1]").' '.strtolower($match[2] ?? 'asc');
    }
}
