<?php

namespace Legaci\Tenancy;

use Closure;
use Legaci\Auth\Auth;
use Legaci\Auth\AuthorizationException;
use Legaci\Container\Resettable;
use Legaci\Database\Connection;
use LogicException;

/**
 * Which tenant the current request, job, or command acts for, and what
 * that means for the database: rows of the tables in config('tenancy.tables')
 * belong to one tenant each, by their tenant_id, and the query builder
 * reads and writes only the current tenant's.
 *
 * The "tenant" middleware sets the tenant from the request; a job queued
 * during it runs for the same tenant; elsewhere, run() sets one:
 *
 *     $tenancy->run($tenancy->find('acme'), fn () => $reports->send());
 *
 * A worker forgets the tenant after every request.
 */
class Tenancy implements Resettable
{
    private ?Tenant $current = null;

    /**
     * @param  array{identify?: string, header?: string, domain?: string, table?: string, key?: string, column?: string, tables?: list<string>, members?: array{table?: string, user?: string, tenant?: string}|null}  $config
     */
    public function __construct(private Connection $db, private array $config = [])
    {
    }

    public function current(): ?Tenant
    {
        return $this->current;
    }

    public function id(): int|string|null
    {
        return $this->current?->id;
    }

    public function check(): bool
    {
        return $this->current !== null;
    }

    /**
     * Act for $tenant, or none, until the end of the request or job.
     */
    public function set(?Tenant $tenant): void
    {
        $this->current = $tenant;
    }

    /**
     * Run $callback for $tenant, then return to the tenant before it.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Tenant $tenant, Closure $callback): mixed
    {
        [$previous, $this->current] = [$this->current, $tenant];

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * The tenant with this key, such as "acme", or null when there's none.
     */
    public function find(string $key): ?Tenant
    {
        return $this->first($this->config['key'] ?? 'slug', $key);
    }

    public function findById(int|string $id): ?Tenant
    {
        return $this->first('id', $id);
    }

    /**
     * Every tenant, in ID order.
     *
     * @return list<Tenant>
     */
    public function all(): array
    {
        $rows = $this->db->select('select * from '.$this->db->quote($this->config['table'] ?? 'tenants').' order by id');

        return array_map($this->tenant(...), $rows);
    }

    /**
     * How requests name their tenant: "header", "subdomain", "path", or "claim".
     */
    public function identifiedBy(): string
    {
        return $this->config['identify'] ?? 'header';
    }

    public function header(): string
    {
        return $this->config['header'] ?? 'X-Tenant';
    }

    public function domain(): string
    {
        return $this->config['domain'] ?? throw new LogicException('Set the domain tenants are subdomains of in config/tenancy.php under [domain], such as "example.com".');
    }

    /**
     * The column that names a row's tenant, when $table's rows belong to
     * tenants; null for a shared table.
     */
    public function columnFor(string $table): ?string
    {
        return in_array($table, $this->config['tables'] ?? [], true) ? ($this->config['column'] ?? 'tenant_id') : null;
    }

    /**
     * Refuse a signed-in user who isn't a member of the current tenant.
     * Members are rows in config('tenancy.members.table') joining a user to
     * a tenant: by default the users table's own tenant_id.
     *
     * @throws AuthorizationException
     */
    public function authorize(Auth $auth): void
    {
        // A token that names its tenant, as with "claim", is its own proof.
        if ($this->current === null || ! $auth->check() || $this->identifiedBy() === 'claim') {
            return;
        }

        $members = ($this->config['members'] ?? []) + ['table' => 'users', 'user' => 'id', 'tenant' => 'tenant_id'];
        $member = $this->db->scalar(sprintf(
            'select 1 from %s where %s = ? and %s = ?',
            $this->db->quote($members['table']),
            $this->db->quote($members['user']),
            $this->db->quote($members['tenant']),
        ), [$auth->id(), $this->current->id]);

        if ($member === null) {
            throw new AuthorizationException('tenant', 'You are not a member of this tenant.');
        }
    }

    public function reset(): void
    {
        $this->current = null;
    }

    private function first(string $column, int|string $value): ?Tenant
    {
        $table = $this->db->quote($this->config['table'] ?? 'tenants');
        $row = $this->db->selectOne("select * from $table where {$this->db->quote($column)} = ?", [$value]);

        return $row === null ? null : $this->tenant($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function tenant(array $row): Tenant
    {
        return new Tenant($row['id'], (string) $row[$this->config['key'] ?? 'slug'], $row);
    }
}
