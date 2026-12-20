<?php

namespace Legaci\Queue;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Throwable;

/**
 * Runs work after the response, in `legaci queue:work`. A job is any
 * serializable object with a handle() method, whose dependencies are
 * injected when it runs:
 *
 *     $queue->push(new SendWelcomeEmail($user->id));
 *     $queue->push(new SendReminder($id), delay: 3600, queue: 'mail');
 *
 * The "database" connection keeps jobs in a table shared by every worker
 * and server; a job pushed inside a transaction appears only once it
 * commits. The "sync" connection runs each job at once, in the request.
 */
final class Queue
{
    /**
     * @param  array{connection?: string, table?: string, failed_table?: string, retry_after?: int}  $config
     */
    public function __construct(private Application $app, private Connection $db, private array $config = [])
    {
    }

    /**
     * Queue a job, and return its ID; a sync queue runs it now and returns null.
     */
    public function push(object $job, int $delay = 0, string $queue = 'default'): ?string
    {
        if (! method_exists($job, 'handle')) {
            throw new \InvalidArgumentException($job::class.' needs a handle() method to be queued.');
        }

        if (($this->config['connection'] ?? 'database') === 'sync') {
            $this->app->call([$job, 'handle']);

            return null;
        }

        $now = time();

        return $this->db->insert($this->table(), [
            'queue' => $queue,
            'payload' => serialize($job),
            'attempts' => 0,
            'available_at' => $now + max(0, $delay),
            'reserved_at' => null,
            'created_at' => $now,
        ]);
    }

    /**
     * Claim the next job that is due on $queue, or one whose worker stopped
     * more than retry_after seconds ago. Claiming bumps its attempts only
     * if no other worker bumped them first, so each run has one worker.
     *
     * @return array{id: int, queue: string, payload: string, attempts: int}|null
     */
    public function reserve(string $queue): ?array
    {
        $now = time();
        $candidates = $this->db->select(
            "select id, attempts from {$this->db->quote($this->table())} where queue = ? and available_at <= ? and (reserved_at is null or reserved_at <= ?) order by id limit 5",
            [$queue, $now, $now - $this->retryAfter()],
        );

        foreach ($candidates as $row) {
            $claimed = $this->db->execute(
                "update {$this->db->quote($this->table())} set reserved_at = ?, attempts = attempts + 1 where id = ? and attempts = ?",
                [$now, (int) $row['id'], (int) $row['attempts']],
            );

            if ($claimed === 1) {
                $payload = $this->db->scalar("select payload from {$this->db->quote($this->table())} where id = ?", [(int) $row['id']]);

                return ['id' => (int) $row['id'], 'queue' => $queue, 'payload' => (string) $payload, 'attempts' => (int) $row['attempts'] + 1];
            }
        }

        return null;
    }

    public function delete(int $id): void
    {
        $this->db->execute("delete from {$this->db->quote($this->table())} where id = ?", [$id]);
    }

    /**
     * Put a claimed job back, to run again after $delay seconds.
     */
    public function release(int $id, int $delay): void
    {
        $this->db->execute(
            "update {$this->db->quote($this->table())} set reserved_at = null, available_at = ? where id = ?",
            [time() + $delay, $id],
        );
    }

    /**
     * Move a job that failed for good to the failed jobs table.
     *
     * @param  array{id: int, queue: string, payload: string}  $job
     */
    public function fail(array $job, Throwable $e): void
    {
        $this->db->transaction(function (Connection $db) use ($job, $e) {
            $db->insert($this->failedTable(), [
                'queue' => $job['queue'],
                'payload' => $job['payload'],
                'exception' => $e::class.': '.$e->getMessage()."\n".$e->getTraceAsString(),
                'failed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->delete($job['id']);
        });
    }

    /**
     * Queue failed jobs again, by ID, or all of them with no IDs, and return
     * how many went back.
     *
     * @param  list<int>  $ids
     */
    public function retry(array $ids = []): int
    {
        return $this->db->transaction(function (Connection $db) use ($ids) {
            $failed = $db->table($this->failedTable());
            $ids === [] || $failed->where('id', $ids);

            foreach ($rows = $failed->orderBy('id')->get() as $row) {
                $db->insert($this->table(), ['queue' => $row['queue'], 'payload' => $row['payload'], 'attempts' => 0, 'available_at' => time(), 'reserved_at' => null, 'created_at' => time()]);
                $db->table($this->failedTable())->where('id', $row['id'])->delete();
            }

            return count($rows);
        });
    }

    /**
     * @return list<array{id: int, queue: string, payload: string, exception: string, failed_at: string}>
     */
    public function failed(): array
    {
        /** @var list<array{id: int, queue: string, payload: string, exception: string, failed_at: string}> */
        return $this->db->table($this->failedTable())->orderBy('id')->get();
    }

    private function table(): string
    {
        return $this->config['table'] ?? 'jobs';
    }

    private function failedTable(): string
    {
        return $this->config['failed_table'] ?? 'failed_jobs';
    }

    private function retryAfter(): int
    {
        return (int) ($this->config['retry_after'] ?? 90);
    }
}
