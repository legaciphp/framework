<?php

namespace Legaci\Testing;

use Closure;
use Legaci\Database\Connection;
use LogicException;

/**
 * Inserts rows for tests, with column values that pass the table's
 * constraints unless a test says otherwise:
 *
 *     final class NoteFactory extends Factory
 *     {
 *         protected string $table = 'notes';
 *
 *         protected function definition(int $n): array
 *         {
 *             return [
 *                 'title' => "Note $n",
 *                 'user_id' => fn () => $this->factory(UserFactory::class)->create()['id'],
 *             ];
 *         }
 *     }
 *
 *     $note = $this->factory(NoteFactory::class)->create(['title' => 'Ship it']);
 *
 * A closure value runs only when nothing overrides it, with the values so
 * far, so a note creates its own user unless the test passes a user_id.
 * $n counts the rows each factory has made in this run, from 1, so values
 * such as emails stay unique.
 */
abstract class Factory
{
    /** The table rows go into. */
    protected string $table;

    /** The column create() reads each new row back by; null for a table without one, such as a pivot. */
    protected ?string $key = 'id';

    /** @var list<array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>> */
    private array $states = [];

    /** @var array<class-string, int> Rows made so far, by factory */
    private static array $counts = [];

    public function __construct(protected Connection $db)
    {
    }

    /**
     * Each new row's column values, before states and a test's own values.
     *
     * @param  int  $n  This row's number, from 1, across the whole test run
     * @return array<string, mixed>
     */
    abstract protected function definition(int $n): array;

    /**
     * A copy that also sets these values on every row, such as
     * ->state(['pinned' => true]), or values computed from the row so far.
     * A factory names its common states as methods that call this.
     *
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $state
     */
    public function state(array|Closure $state): static
    {
        $copy = clone $this;
        $copy->states[] = $state;

        return $copy;
    }

    /**
     * One row's values without inserting it, such as a request body.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function make(array $values = []): array
    {
        $row = $this->definition(self::$counts[static::class] = (self::$counts[static::class] ?? 0) + 1);

        foreach ($this->states as $state) {
            $row = [...$row, ...($state instanceof Closure ? $state($row) : $state)];
        }

        $row = [...$row, ...$values];

        foreach ($row as $column => $value) {
            if ($value instanceof Closure) {
                $row[$column] = $value($row);
            }
        }

        return $row;
    }

    /**
     * Insert one row and return it as the database stored it, with its ID
     * and any column defaults.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function create(array $values = []): array
    {
        $row = $this->make($values);

        // A tenant's table gets the current tenant, as the query builder's insert() sets it.
        if (($tenant = $this->db->tenantFor($this->table)) !== null && $tenant[1] !== null) {
            $row[$tenant[0]] ??= $tenant[1];
        }

        $id = $this->db->insert($this->table, $row);

        if ($this->key === null) {
            return $row;
        }

        $key = $row[$this->key] ?? $id;

        return $this->db->table($this->table)->withoutTenant()->where($this->key, $key)->first()
            ?? throw new LogicException("Row [$key] wasn't found in [{$this->table}] by [{$this->key}] after inserting it; set \$key to the factory's key column.");
    }

    /**
     * Insert $count rows, each with $values.
     *
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    public function createMany(int $count, array $values = []): array
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = $this->create($values);
        }

        return $rows;
    }

    /**
     * Another factory on the same connection, for a row this one needs.
     *
     * @template F of Factory
     *
     * @param  class-string<F>  $class
     * @return F
     */
    protected function factory(string $class): Factory
    {
        return new $class($this->db);
    }
}
