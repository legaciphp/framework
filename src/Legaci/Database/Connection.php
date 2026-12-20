<?php

namespace Legaci\Database;

use Closure;
use InvalidArgumentException;
use Legaci\Container\Resettable;
use Legaci\Pagination\Page;
use Legaci\Telemetry\Telemetry;
use Legaci\Tenancy\Tenancy;
use OpenTelemetry\API\Trace\SpanKind;
use PDO;
use Throwable;

/**
 * A database connection over PDO, opened on first use. Write SQL, bind
 * values by name or position, and read rows as arrays or as typed objects:
 *
 *     $notes = $db->fetch(Note::class, 'select * from notes where user_id = :user', ['user' => $id]);
 *
 * A long-running worker keeps the connection open across requests and rolls
 * back any transaction a request left open.
 */
class Connection implements Resettable
{
    protected ?PDO $pdo = null;

    protected int $transactions = 0;

    /** @var list<Closure(): void> Work waiting for the outermost transaction to commit */
    protected array $afterCommit = [];

    protected ?Tenancy $tenancy = null;

    /**
     * @param  array{driver: string, database?: string, host?: string, port?: int|string, username?: string, password?: string, charset?: string, pragmas?: array<string, string|int>, options?: array<int, mixed>}  $config
     */
    public function __construct(protected array $config, protected RowMapper $mapper = new RowMapper(), protected ?Telemetry $telemetry = null)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    public function driver(): string
    {
        return $this->config['driver'];
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $bindings = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run($sql, $bindings)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = []): ?array
    {
        return $this->run($sql, $bindings)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The first column of the first row, such as a count.
     */
    public function scalar(string $sql, array $bindings = []): mixed
    {
        $value = $this->run($sql, $bindings)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Rows as objects of $class, built through its constructor: column
     * "created_at" fills parameter $createdAt, converted to its type.
     *
     * $with names the relations to load, such as ['author', 'comments.user']
     * for each comment's user too: parameters with a relation attribute,
     * such as #[BelongsTo], each loaded for every row in one query. A
     * relation not named is left unset, so its field is left out of JSON.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  list<string>  $with
     * @return list<T>
     */
    public function fetch(string $class, string $sql, array $bindings = [], array $with = []): array
    {
        return $this->mapRows($class, $this->select($sql, $bindings), $with);
    }

    /**
     * Rows already read, as objects of $class, as fetch() builds them, with
     * the relations $with names.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $with
     * @return list<T>
     */
    public function mapRows(string $class, array $rows, array $with = []): array
    {
        if ($with === [] || $rows === []) {
            return array_map(fn (array $row) => $this->mapper->map($class, $row), $rows);
        }

        // "comments.user" loads comments, then each comment's user.
        $nested = [];

        foreach ($with as $path) {
            [$name, $rest] = explode('.', $path, 2) + [1 => null];
            $nested[$name] ??= [];

            if ($rest !== null) {
                $nested[$name][] = $rest;
            }
        }

        $relations = $this->mapper->relations($class);
        $loaded = [];

        foreach ($nested as $name => $paths) {
            if (! isset($relations[$name])) {
                throw new InvalidArgumentException("[$class] has no relation [$name]".($relations === [] ? '.' : '; it has '.implode(', ', array_keys($relations)).'.'));
            }

            [$relation, $parameter, $related] = $relations[$name];
            $loaded[$name] = $relation->load($this, $rows, $parameter, $related, $paths);
        }

        $objects = [];

        foreach ($rows as $i => $row) {
            $objects[] = $this->mapper->map($class, $row, array_map(fn (array $values) => $values[$i], $loaded));
        }

        return $objects;
    }

    /**
     * One row as an object of $class, as fetch() builds them.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  list<string>  $with
     * @return T
     */
    public function mapRow(string $class, array $row, array $with = []): object
    {
        return $this->mapRows($class, [$row], $with)[0];
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  list<string>  $with
     * @return T|null
     */
    public function fetchOne(string $class, string $sql, array $bindings = [], array $with = []): ?object
    {
        $row = $this->selectOne($sql, $bindings);

        return $row === null ? null : $this->mapRow($class, $row, $with);
    }

    /**
     * Page $page, of $perPage rows, of a select's results, with the total
     * counted by the same query. Give the query an "order by" so pages don't
     * overlap; Page::map() turns rows into anything else.
     *
     * @return Page<array<string, mixed>>
     */
    public function selectPage(string $sql, array $bindings, int $page, int $perPage): Page
    {
        $total = (int) $this->scalar("select count(*) from ($sql) as legaci_page", $bindings);
        $offset = ($page - 1) * $perPage;

        // Inlined as integers, so they work with named and positional bindings alike.
        $rows = $offset >= $total ? [] : $this->select(
            "$sql limit ".(int) $perPage.' offset '.(int) $offset,
            $bindings,
        );

        return Page::of($rows, $total, $page, $perPage);
    }

    /**
     * Like selectPage(), with rows as objects of $class, as fetch() builds them.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  list<string>  $with
     * @return Page<T>
     */
    public function fetchPage(string $class, string $sql, array $bindings, int $page, int $perPage, array $with = []): Page
    {
        $page = $this->selectPage($sql, $bindings, $page, $perPage);

        return new Page($this->mapRows($class, $page->data, $with), $page->meta);
    }

    /**
     * Run an insert, update, delete, or other statement and return the
     * number of rows it changed.
     */
    public function execute(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    /**
     * Insert one row and return its generated ID: its "id" column on
     * Postgres, or the auto-increment value elsewhere.
     *
     * @param  array<string, mixed>  $values  Column names to values
     */
    public function insert(string $table, array $values): string
    {
        $columns = implode(', ', array_map($this->quote(...), array_keys($values)));
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $sql = "insert into {$this->quote($table)} ($columns) values ($placeholders)";

        // Postgres's lastval() fails on a table without a sequence, and the
        // failure aborts the transaction around it, so read the row back instead.
        if ($this->driver() === 'pgsql') {
            return (string) ($this->run("$sql returning *", array_values($values))->fetch(PDO::FETCH_ASSOC)['id'] ?? '');
        }

        $this->run($sql, array_values($values));

        return (string) $this->pdo()->lastInsertId();
    }

    /**
     * Run $callback in a transaction: commit when it returns, roll back and
     * rethrow when it throws. A transaction started inside another joins it.
     *
     * @template T
     *
     * @param  Closure(self): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        if ($this->transactions++ === 0) {
            $this->pdo()->beginTransaction();
        }

        try {
            $result = $callback($this);
        } catch (Throwable $e) {
            if (--$this->transactions === 0) {
                $this->afterCommit = [];

                if ($this->pdo()->inTransaction()) {
                    $this->pdo()->rollBack();
                }
            }

            throw $e;
        }

        if (--$this->transactions === 0) {
            // MySQL commits table changes such as "create table" at once, which
            // ends the transaction early; there is nothing left to commit then.
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->commit();
            }

            [$callbacks, $this->afterCommit] = [$this->afterCommit, []];

            foreach ($callbacks as $callback) {
                $callback();
            }
        }

        return $result;
    }

    /**
     * Run $callback once the outermost transaction commits, or now outside
     * one; a rollback drops it. For writes to other systems, such as Redis,
     * that must not happen when the database changes don't.
     *
     * @param  Closure(): void  $callback
     */
    public function afterCommit(Closure $callback): void
    {
        if ($this->transactions === 0) {
            $callback();

            return;
        }

        $this->afterCommit[] = $callback;
    }

    /**
     * Roll back a transaction the request left open, so the next request on
     * this worker doesn't run inside it.
     */
    public function reset(): void
    {
        $this->transactions = 0;
        $this->afterCommit = [];

        if ($this->pdo?->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    protected function run(string $sql, array $bindings): \PDOStatement
    {
        return $this->telemetry?->on ? $this->observed($sql, $bindings) : $this->statement($sql, $bindings);
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    private function statement(string $sql, array $bindings): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);

        foreach ($bindings as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : ':'.ltrim($key, ':'),
                $value instanceof \BackedEnum ? $value->value : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value),
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                },
            );
        }

        $statement->execute();

        return $statement;
    }

    /**
     * Run a statement inside a client span, when tracing is on, and record
     * how long it took, when metrics are on. The span carries the SQL with
     * its placeholders, never the bound values, which may be personal data;
     * the metric carries only the operation, so each query isn't its own
     * series.
     *
     * @param  array<int|string, mixed>  $bindings
     */
    private function observed(string $sql, array $bindings): \PDOStatement
    {
        assert($this->telemetry !== null);
        $started = hrtime(true);
        $operation = strtoupper(strtok(ltrim($sql), " \n\t(") ?: 'QUERY');
        $attributes = [
            'db.system.name' => $this->driver() === 'pgsql' ? 'postgresql' : $this->driver(),
            'db.operation.name' => $operation,
            'db.namespace' => $this->config['database'] ?? null,
        ];
        $span = $this->telemetry->tracing ? $this->telemetry->start($operation, SpanKind::KIND_CLIENT, $attributes + ['db.query.text' => $sql]) : null;
        $error = null;

        try {
            return $this->statement($sql, $bindings);
        } catch (Throwable $e) {
            $error = $e::class;

            if ($span !== null) {
                $this->telemetry->fail($span, $e);
            }

            throw $e;
        } finally {
            $span?->end();

            if ($this->telemetry->metrics) {
                $this->telemetry->record('db.client.operation.duration', (hrtime(true) - $started) / 1e9, $attributes + ($error !== null ? ['error.type' => $error] : []));
            }
        }
    }

    /**
     * Quote a table or column name, such as "notes" or "notes.user_id", so
     * any string is safe in SQL as a name.
     */
    public function quote(string $identifier): string
    {
        $quote = $this->driver() === 'mysql' ? '`' : '"';

        return implode('.', array_map(fn (string $part) => $quote.str_replace($quote, $quote.$quote, $part).$quote, explode('.', $identifier)));
    }

    /**
     * Scope the query builder's queries on tenants' tables to the current
     * tenant; the tenancy provider calls it when config('tenancy.tables') lists any.
     */
    public function useTenancy(?Tenancy $tenancy): void
    {
        $this->tenancy = $tenancy;
    }

    /**
     * The column naming $table's tenant and the current tenant's ID, null
     * when no tenant is set; null instead for a table tenants share.
     *
     * @return array{string, int|string|null}|null
     */
    public function tenantFor(string $table): ?array
    {
        if ($this->tenancy === null || ($column = $this->tenancy->columnFor($table)) === null) {
            return null;
        }

        return [$column, $this->tenancy->id()];
    }

    /**
     * Start a query on one table, for the everyday filtering, sorting, and
     * paging; write SQL for the rest.
     */
    public function table(string $table): Query
    {
        return new Query($this, $table);
    }

    protected function connect(): PDO
    {
        $config = $this->config;
        $database = $config['database'] ?? '';
        $options = ($config['options'] ?? []) + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $dsn = match ($config['driver']) {
            'sqlite' => 'sqlite:'.$database,
            'mysql' => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $config['host'] ?? '127.0.0.1', $config['port'] ?? 3306, $database, $config['charset'] ?? 'utf8mb4'),
            'pgsql' => sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'] ?? '127.0.0.1', $config['port'] ?? 5432, $database),
            default => throw new InvalidArgumentException("Unsupported database driver [{$config['driver']}]; use sqlite, mysql, or pgsql."),
        };

        if ($config['driver'] === 'sqlite' && $database !== ':memory:' && ! is_file($database)) {
            throw new InvalidArgumentException("SQLite database [$database] does not exist; create it with `touch` or run `php legaci migrate`.");
        }

        $pdo = new PDO($dsn, $config['username'] ?? null, $config['password'] ?? null, $options);

        // Pragmas are SQLite's; a config that switches drivers can keep them.
        foreach ($config['driver'] === 'sqlite' ? $config['pragmas'] ?? [] : [] as $pragma => $value) {
            $pdo->exec("pragma $pragma = $value");
        }

        return $pdo;
    }
}
