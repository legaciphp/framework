<?php

namespace Legaci\Queue;

use Legaci\Database\Connection;

/**
 * Keeps jobs in a table shared by every worker and server. A job pushed
 * inside a transaction appears only once it commits, like any row.
 */
final class DatabaseDriver implements Driver
{
    public function __construct(private Connection $db, private string $table = 'jobs')
    {
    }

    public function push(string $queue, string $payload, int $availableAt): int
    {
        return (int) $this->db->insert($this->table, [
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => $availableAt,
            'reserved_at' => null,
            'created_at' => time(),
        ]);
    }

    /**
     * Claiming bumps a job's attempts only if no other worker bumped them
     * first, so each run has one worker.
     */
    public function reserve(string $queue, int $retryAfter): ?array
    {
        $now = time();
        $table = $this->db->quote($this->table);
        $candidates = $this->db->select(
            "select id, attempts from $table where queue = ? and available_at <= ? and (reserved_at is null or reserved_at <= ?) order by id limit 5",
            [$queue, $now, $now - $retryAfter],
        );

        foreach ($candidates as $row) {
            $claimed = $this->db->execute(
                "update $table set reserved_at = ?, attempts = attempts + 1 where id = ? and attempts = ?",
                [$now, (int) $row['id'], (int) $row['attempts']],
            );

            if ($claimed === 1) {
                $payload = $this->db->scalar("select payload from $table where id = ?", [(int) $row['id']]);

                return ['id' => (int) $row['id'], 'queue' => $queue, 'payload' => (string) $payload, 'attempts' => (int) $row['attempts'] + 1];
            }
        }

        return null;
    }

    public function delete(array $job): void
    {
        $this->db->execute("delete from {$this->db->quote($this->table)} where id = ?", [$job['id']]);
    }

    public function release(array $job, int $availableAt): void
    {
        $this->db->execute(
            "update {$this->db->quote($this->table)} set reserved_at = null, available_at = ? where id = ?",
            [$availableAt, $job['id']],
        );
    }
}
