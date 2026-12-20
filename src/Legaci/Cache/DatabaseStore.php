<?php

namespace Legaci\Cache;

use Legaci\Database\Connection;

/**
 * Keeps values in a database table, shared by every worker and server:
 *
 *     create table cache_entries (name varchar(255) primary key, value text not null, expires_at integer);
 *
 * Values are stored serialized, so keep the table out of reach of anyone
 * you wouldn't let run code. Expired rows read as missing, and the
 * scheduler's hourly prune deletes them.
 */
final class DatabaseStore implements Store
{
    public function __construct(private Connection $db, private string $table = 'cache_entries')
    {
    }

    public function get(string $key): mixed
    {
        $row = $this->db->selectOne("select value, expires_at from {$this->table()} where name = ?", [$key]);

        if ($row === null || ($row['expires_at'] !== null && (int) $row['expires_at'] <= time())) {
            return null;
        }

        return unserialize($row['value']);
    }

    public function put(string $key, mixed $value, ?int $seconds): void
    {
        $this->db->transaction(function (Connection $db) use ($key, $value, $seconds) {
            $db->execute("delete from {$this->table()} where name = ?", [$key]);
            $db->insert($this->table, ['name' => $key, 'value' => serialize($value), 'expires_at' => $seconds === null ? null : time() + $seconds]);
        });
    }

    public function forget(string $key): void
    {
        $this->db->execute("delete from {$this->table()} where name = ?", [$key]);
    }

    /**
     * One upsert does the counting, so two workers can't both read 4 and
     * write 5. The counter is stored serialized, as "i:5;", like any value.
     */
    public function increment(string $key, int $seconds): int
    {
        $now = time();
        $table = $this->table();

        $sql = $this->db->driver() === 'mysql'
            ? "insert into $table (name, value, expires_at) values (?, 'i:1;', ?)
               on duplicate key update
                 value = if(expires_at is not null and expires_at <= ?, 'i:1;', concat('i:', cast(substr(value, 3, length(value) - 3) as signed) + 1, ';')),
                 expires_at = if(expires_at is not null and expires_at <= ?, values(expires_at), expires_at)"
            : "insert into $table (name, value, expires_at) values (?, 'i:1;', ?)
               on conflict (name) do update set
                 value = case when $table.expires_at is not null and $table.expires_at <= ? then 'i:1;'
                   else 'i:' || (cast(substr($table.value, 3, length($table.value) - 3) as integer) + 1) || ';' end,
                 expires_at = case when $table.expires_at is not null and $table.expires_at <= ? then excluded.expires_at
                   else $table.expires_at end";

        return $this->db->transaction(function (Connection $db) use ($sql, $key, $now, $seconds) {
            $db->execute($sql, [$key, $now + $seconds, $now, $now]);

            return (int) unserialize($db->scalar("select value from {$this->table()} where name = ?", [$key]));
        });
    }

    /**
     * Delete expired rows, which otherwise stay until their key is written again.
     */
    public function prune(): int
    {
        return $this->db->execute("delete from {$this->table()} where expires_at is not null and expires_at <= ?", [time()]);
    }

    private function table(): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $this->table) ? $this->table : throw new \InvalidArgumentException("Invalid cache table name [{$this->table}].");
    }
}
