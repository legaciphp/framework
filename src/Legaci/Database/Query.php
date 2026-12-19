<?php

namespace Legaci\Database;

use InvalidArgumentException;
use Legaci\Pagination\Page;

/**
 * A query on one table, built a call at a time and run by the call that
 * reads or writes:
 *
 *     $db->table('notes')->where('user_id', $id)->where('pinned', true)->orderBy('id', 'desc')->fetch(Note::class);
 *     $db->table('notes')->where('id', $id)->update(['title' => $title]);
 *
 * Values are always bound, and column names must be plain names, which
 * are quoted, so a sort column taken from a request can't inject SQL. Joins, grouping,
 * and anything else stay plain SQL through Connection.
 */
final class Query
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    /** @var list<string> */
    private array $columns = [];

    /** @var list<string> */
    private array $wheres = [];

    private array $bindings = [];

    /** @var list<string> */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    public function __construct(private Connection $db, private string $table)
    {
    }

    /**
     * The columns to read; every column by default.
     */
    public function select(string ...$columns): self
    {
        $this->columns = $columns;

        return $this;
    }

    /**
     * where('id', 5), where('votes', '>', 10), where('deleted_at', null) for
     * "is null", and where('status', ['draft', 'review']) for "in".
     */
    public function where(string $column, mixed $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }

        $operator = strtolower((string) $operator);
        $quoted = $this->column($column);

        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unknown operator [$operator]; use one of ".implode(', ', self::OPERATORS).'.');
        }

        if ($value === null || is_array($value)) {
            $not = in_array($operator, ['!=', '<>'], true);

            if (! $not && $operator !== '=') {
                throw new InvalidArgumentException("Compare [$column] to null or a list with = or != only.");
            }

            if ($value === null) {
                $this->wheres[] = $quoted.($not ? ' is not null' : ' is null');
            } elseif ($value === []) {
                $this->wheres[] = $not ? '1 = 1' : '1 = 0';
            } else {
                $this->wheres[] = $quoted.($not ? ' not in (' : ' in (').implode(', ', array_fill(0, count($value), '?')).')';
                array_push($this->bindings, ...array_values($value));
            }

            return $this;
        }

        $this->wheres[] = "$quoted $operator ?";
        $this->bindings[] = $value;

        return $this;
    }

    /**
     * A condition in SQL with positional bindings, such as
     * whereRaw('lower(email) = ?', [$email]).
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $this->wheres[] = "($sql)";
        array_push($this->bindings, ...array_values($bindings));

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Order by [$column] asc or desc, not [$direction].");
        }

        $this->orders[] = $this->column($column)." $direction";

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = max(0, $offset);

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get(): array
    {
        return $this->db->select($this->selectSql(), $this->bindings);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        return $this->db->selectOne($this->selectSql(1), $this->bindings);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    public function fetch(string $class): array
    {
        return $this->db->fetch($class, $this->selectSql(), $this->bindings);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    public function fetchOne(string $class): ?object
    {
        return $this->db->fetchOne($class, $this->selectSql(1), $this->bindings);
    }

    /**
     * One page of rows, as arrays or as objects of $class, with the total
     * the query matches. Order the query so pages don't overlap.
     *
     * @return Page<mixed>
     */
    public function page(int $page, int $perPage, ?string $class = null): Page
    {
        $sql = $this->selectSql(withLimit: false);

        return $class === null
            ? $this->db->selectPage($sql, $this->bindings, $page, $perPage)
            : $this->db->fetchPage($class, $sql, $this->bindings, $page, $perPage);
    }

    /**
     * The first row's value in $column, or null without a row.
     */
    public function value(string $column): mixed
    {
        return (clone $this)->select($column)->first()[$column] ?? null;
    }

    public function count(): int
    {
        return (int) $this->db->scalar("select count(*) from {$this->db->quote($this->table)}{$this->whereSql()}", $this->bindings);
    }

    public function exists(): bool
    {
        return $this->db->scalar("select 1 from {$this->db->quote($this->table)}{$this->whereSql()} limit 1", $this->bindings) !== null;
    }

    /**
     * Insert one row and return its generated ID.
     *
     * @param  array<string, mixed>  $values
     */
    public function insert(array $values): string
    {
        return $this->db->insert($this->table, $values);
    }

    /**
     * Set columns on every row the query matches, and return how many changed.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        $sets = implode(', ', array_map(fn (string $column) => $this->column($column).' = ?', array_keys($values)));

        return $this->db->execute("update {$this->db->quote($this->table)} set $sets{$this->whereSql()}", [...array_values($values), ...$this->bindings]);
    }

    /**
     * Delete every row the query matches, and return how many went. Without
     * a where(), that's every row in the table.
     */
    public function delete(): int
    {
        return $this->db->execute("delete from {$this->db->quote($this->table)}{$this->whereSql()}", $this->bindings);
    }

    /**
     * The select this query runs, with ? for each of getBindings().
     */
    public function toSql(): string
    {
        return $this->selectSql();
    }

    private function selectSql(?int $limit = null, bool $withLimit = true): string
    {
        $columns = $this->columns === [] ? '*' : implode(', ', array_map($this->column(...), $this->columns));
        $sql = "select $columns from {$this->db->quote($this->table)}{$this->whereSql()}";

        if ($this->orders !== []) {
            $sql .= ' order by '.implode(', ', $this->orders);
        }

        $limit ??= $this->limit;

        if ($withLimit && ($limit !== null || $this->offset !== null)) {
            // MySQL and SQLite need a limit before an offset, so an offset alone gets "no limit".
            $sql .= ' limit '.($limit ?? match ($this->db->driver()) {
                'mysql' => PHP_INT_MAX,
                'pgsql' => 'all',
                default => -1,
            });
            $sql .= $this->offset !== null ? " offset {$this->offset}" : '';
        }

        return $sql;
    }

    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * A column name, quoted; anything but letters, digits, and underscores,
     * with an optional "table." first, is refused rather than quoted, since
     * SQLite reads a quoted name that matches no column as a string.
     */
    private function column(string $name): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name)) {
            throw new InvalidArgumentException("[$name] isn't a column name.");
        }

        return $this->db->quote($name);
    }

    private function whereSql(): string
    {
        return $this->wheres === [] ? '' : ' where '.implode(' and ', $this->wheres);
    }
}
