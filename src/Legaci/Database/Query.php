<?php

namespace Legaci\Database;

use InvalidArgumentException;
use Legaci\Http\FieldNames;
use Legaci\Pagination\CursorPage;
use Legaci\Pagination\Page;
use Legaci\Validation\ValidationException;
use LogicException;
use ReflectionClass;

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
 *
 * On a table whose rows belong to tenants, every query reads, changes, and
 * deletes only the current tenant's rows, and insert() sets the tenant;
 * with no current tenant, it throws rather than touch every tenant's rows.
 */
final class Query
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    /**
     * Each class's #[Filter] and #[Sort] fields, read by reflection once,
     * since a worker filters with the same classes on every request.
     *
     * @var array<class-string, list<array{string, Filter|Sort, ?string}>>
     */
    private static array $filters = [];

    /** @var list<string> */
    private array $columns = [];

    /** @var list<string> */
    private array $wheres = [];

    private array $bindings = [];

    /** @var list<array{string, string}> Column names and directions, in order. */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    /** @var list<string> */
    private array $with = [];

    /** @var array{string, int|string|null}|null The tenant column, and the current tenant's ID */
    private ?array $tenant;

    public function __construct(private Connection $db, private string $table)
    {
        $this->tenant = $db->tenantFor($table);
    }

    /**
     * Reach every tenant's rows, such as for a report across tenants or to
     * move a row to another tenant. Use it where no request picks the rows.
     */
    public function withoutTenant(): self
    {
        $this->tenant = null;

        return $this;
    }

    /**
     * The columns to read; every column by default.
     */
    public function select(string ...$columns): self
    {
        $this->columns = array_values($columns);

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

    /**
     * Apply an Input's #[Filter] fields that the client sent, and its
     * #[Sort] field's order:
     *
     *     $db->table('notes')->filter($query)->cursorPage($cursor->cursor, $cursor->perPage, Note::class);
     *
     * Every value is bound and every column comes from the attributes, so
     * nothing a client sends reaches the SQL as anything but a value.
     */
    public function filter(object $input): self
    {
        foreach (self::$filters[$input::class] ??= self::describeFilters($input::class) as [$property, $attribute, $column]) {
            $value = $input->{$property};

            if ($attribute instanceof Sort) {
                foreach ($value === null ? [] : $attribute->orders($value) as [$sortColumn, $direction]) {
                    $this->orderBy($sortColumn, $direction);
                }
            } elseif ($value !== null && $value !== []) {
                $this->applyFilter((string) $column, $attribute->op, $value);
            }
        }

        return $this;
    }

    /**
     * @param  class-string  $class
     * @return list<array{string, Filter|Sort, ?string}>
     */
    private static function describeFilters(string $class): array
    {
        $fields = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $attribute = ($parameter->getAttributes(Filter::class)[0] ?? $parameter->getAttributes(Sort::class)[0] ?? null)?->newInstance();

            if ($attribute === null) {
                continue;
            }

            if (! $parameter->isPromoted()) {
                throw new LogicException("$class's {$parameter->getName()} must be a promoted public property for filter() to read it.");
            }

            $column = $attribute instanceof Filter ? ($attribute->column ?? FieldNames::snake($parameter->getName())) : null;
            $fields[] = [$parameter->getName(), $attribute, $column];
        }

        return $fields ?: throw new LogicException("$class has no #[Filter] or #[Sort] fields for filter() to apply.");
    }

    private function applyFilter(string $column, string $op, mixed $value): void
    {
        if (is_array($value) && ! in_array($op, ['=', '!='], true)) {
            throw new LogicException("A list can only filter [$column] with = or !=, not [$op].");
        }

        if ($op === 'contains' || $op === 'starts_with') {
            // "!" escapes the wildcards, since a backslash means different things to each database.
            $pattern = strtr((string) $value, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $this->whereRaw('lower('.$this->column($column).") like lower(?) escape '!'", [($op === 'contains' ? '%' : '').$pattern.'%']);

            return;
        }

        $this->where($column, $op, $value);
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Order by [$column] asc or desc, not [$direction].");
        }

        $this->column($column);
        $this->orders[] = [$column, $direction];

        return $this;
    }

    /**
     * Relations for fetch(), fetchOne(), page(), and cursorPage() to load,
     * such as with('author', 'comments.user'), each in one query for all
     * the rows. Relations not named are left out of the objects' JSON.
     */
    public function with(string ...$relations): self
    {
        $this->with = [...$this->with, ...array_values($relations)];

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
        return $this->db->select($this->selectSql(), $this->bindings());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        return $this->db->selectOne($this->selectSql(1), $this->bindings());
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    public function fetch(string $class): array
    {
        return $this->db->fetch($class, $this->selectSql(), $this->bindings(), $this->with);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    public function fetchOne(string $class): ?object
    {
        return $this->db->fetchOne($class, $this->selectSql(1), $this->bindings(), $this->with);
    }

    /**
     * One page of rows, as arrays or as objects of $class, with the total
     * the query matches. Order the query so pages don't overlap.
     *
     * @param  class-string|null  $class
     * @return Page<mixed>
     */
    public function page(int $page, int $perPage, ?string $class = null): Page
    {
        $sql = $this->selectSql(withLimit: false);

        return $class === null
            ? $this->db->selectPage($sql, $this->bindings(), $page, $perPage)
            : $this->db->fetchPage($class, $sql, $this->bindings(), $page, $perPage, $this->with);
    }

    /**
     * Up to $perPage rows after $cursor, as arrays or as objects of $class,
     * with the cursor for the rows after them. A null cursor starts at the
     * first row. The query must be ordered, and the order must end with a
     * column no two rows share, such as orderBy('created_at', 'desc')
     * ->orderBy('id', 'desc'); the order's columns must not be null.
     *
     * Unlike page(), it counts nothing and skips nothing: it reads only the
     * rows it returns, plus one to learn whether more follow.
     *
     * @param  class-string|null  $class
     * @return CursorPage<mixed>
     */
    public function cursorPage(?string $cursor, int $perPage, ?string $class = null): CursorPage
    {
        if ($this->orders === []) {
            throw new LogicException('Order the query with orderBy() before cursorPage(), ending with a unique column such as id.');
        }

        $query = clone $this;

        if ($cursor !== null && $cursor !== '') {
            $query->after($this->decodeCursor($cursor));
        }

        $limit = max(1, $perPage);
        $rows = $this->db->select($query->selectSql($limit + 1), $query->bindings());
        $next = null;

        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = $this->encodeCursor($rows[$limit - 1]);
        }

        return CursorPage::of($class === null ? $rows : $this->db->mapRows($class, $rows, $this->with), $next, $perPage);
    }

    /**
     * Keep only rows after $values in this query's order: for orders a and
     * b, a past its value, or a equal and b past its value.
     *
     * @param  list<scalar>  $values
     */
    private function after(array $values): void
    {
        $ors = [];
        $bindings = [];

        foreach ($this->orders as $i => [$column, $direction]) {
            $ands = [];

            foreach (array_slice($this->orders, 0, $i) as $j => [$equal]) {
                $ands[] = $this->column($equal).' = ?';
                $bindings[] = $values[$j];
            }

            $ands[] = $this->column($column).($direction === 'asc' ? ' > ?' : ' < ?');
            $bindings[] = $values[$i];
            $ors[] = '('.implode(' and ', $ands).')';
        }

        $this->whereRaw(implode(' or ', $ors), $bindings);
    }

    /**
     * The order columns' values in $row, as an opaque URL-safe string.
     */
    private function encodeCursor(array $row): string
    {
        $values = [];

        foreach ($this->orders as [$column]) {
            $key = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;

            if (! array_key_exists($key, $row)) {
                throw new LogicException("Select the order column [$column] for cursorPage() to read it from each row.");
            }

            if ($row[$key] === null) {
                throw new LogicException("Cursor pagination can't continue after a null in the order column [$column]; order by columns that are never null.");
            }

            $values[] = $row[$key];
        }

        return rtrim(strtr(base64_encode(json_encode($values, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @return list<scalar>
     */
    private function decodeCursor(string $cursor): array
    {
        $values = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($values) || ! array_is_list($values) || count($values) !== count($this->orders)
            || array_filter($values, fn ($value) => ! is_scalar($value)) !== []) {
            throw new ValidationException(['cursor' => ['The cursor is invalid; send one an earlier response gave.']]);
        }

        return $values;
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
        return (int) $this->db->scalar("select count(*) from {$this->db->quote($this->table)}{$this->whereSql()}", $this->bindings());
    }

    public function exists(): bool
    {
        return $this->db->scalar("select 1 from {$this->db->quote($this->table)}{$this->whereSql()} limit 1", $this->bindings()) !== null;
    }

    /**
     * Insert one row and return its generated ID.
     *
     * @param  array<string, mixed>  $values
     */
    public function insert(array $values): string
    {
        if ($this->tenant !== null) {
            [$column, $id] = $this->tenantScope();
            $values[$column] ??= $id;

            if ((string) $values[$column] !== (string) $id) {
                throw new LogicException("Insert into [{$this->table}] for another tenant only with withoutTenant().");
            }
        }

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

        if ($this->tenant !== null && array_key_exists($this->tenant[0], $values) && (string) $values[$this->tenant[0]] !== (string) $this->tenantScope()[1]) {
            throw new LogicException("Move rows in [{$this->table}] to another tenant only with withoutTenant().");
        }

        $sets = implode(', ', array_map(fn (string $column) => $this->column($column).' = ?', array_keys($values)));

        return $this->db->execute("update {$this->db->quote($this->table)} set $sets{$this->whereSql()}", [...array_values($values), ...$this->bindings()]);
    }

    /**
     * Delete every row the query matches, and return how many went. Without
     * a where(), that's every row in the table.
     */
    public function delete(): int
    {
        return $this->db->execute("delete from {$this->db->quote($this->table)}{$this->whereSql()}", $this->bindings());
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
            $sql .= ' order by '.implode(', ', array_map(fn (array $order) => $this->column($order[0])." $order[1]", $this->orders));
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
        return $this->bindings();
    }

    /**
     * The where clauses' bindings, after the tenant's ID when scoped.
     */
    private function bindings(): array
    {
        return $this->tenant === null ? $this->bindings : [$this->tenantScope()[1], ...$this->bindings];
    }

    /**
     * @return array{string, int|string}
     */
    private function tenantScope(): array
    {
        [$column, $id] = $this->tenant ?? throw new LogicException('Not scoped to a tenant.');

        return [$column, $id ?? throw new LogicException("[{$this->table}] belongs to tenants, but no tenant is set. Put the route behind the \"tenant\" middleware, use Tenancy::run(), or call withoutTenant() to reach every tenant's rows.")];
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
        $wheres = $this->tenant === null ? $this->wheres : [$this->column($this->tenantScope()[0]).' = ?', ...$this->wheres];

        return $wheres === [] ? '' : ' where '.implode(' and ', $wheres);
    }
}
