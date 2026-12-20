<?php

namespace Legaci\Queue;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Redis\Redis;
use Legaci\Telemetry\Telemetry;
use Legaci\Tenancy\ForTenant;
use Legaci\Tenancy\Tenancy;
use LogicException;
use OpenTelemetry\API\Trace\SpanKind;
use Throwable;

/**
 * Runs work after the response, in `legaci queue:work`. A job is any
 * serializable object with a handle() method, whose dependencies are
 * injected when it runs:
 *
 *     $queue->push(new SendWelcomeEmail($user->id));
 *     $queue->push(new SendReminder($id), delay: 3600, queue: 'mail');
 *
 * The "database" and "redis" connections keep jobs where every worker and
 * server shares them; a job pushed inside a transaction appears only once
 * it commits. Failed jobs go to a database table with either. The "sync"
 * connection runs each job at once, in the request.
 */
final class Queue
{
    /**
     * @param  array{connection?: string, table?: string, failed_table?: string, retry_after?: int}  $config
     */
    private ?Driver $driver = null;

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

        if ($this->connection() === 'sync') {
            $this->app->call([$job, 'handle']);

            return null;
        }

        $telemetry = $this->app->make(Telemetry::class);
        $tenant = $this->app->make(Tenancy::class)->id();
        // A job queued for a tenant runs for it; the worker reads the wrapper.
        $payload = $tenant === null ? $job : new ForTenant($job, $tenant);

        if (! $telemetry->tracing) {
            return (string) $this->driver()->push($queue, serialize($payload), time() + max(0, $delay));
        }

        // The job carries this span's context, so the span that runs it can link back here.
        $span = $telemetry->start("send $queue", SpanKind::KIND_PRODUCER, [
            'messaging.system' => 'legaci',
            'messaging.operation.type' => 'send',
            'messaging.destination.name' => $queue,
            'legaci.job.class' => $job::class,
        ]);
        $scope = $span->activate();

        try {
            $id = (string) $this->driver()->push($queue, serialize(new Traced($payload, $telemetry->inject($span))), time() + max(0, $delay));
            $span->setAttribute('messaging.message.id', $id);

            return $id;
        } catch (Throwable $e) {
            $telemetry->fail($span, $e);

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * Claim the next job that is due on $queue, or one whose worker stopped
     * more than retry_after seconds ago. Each claim counts as an attempt and
     * goes to one worker.
     *
     * @return array{id: int, queue: string, payload: string, attempts: int, reserved?: string}|null
     */
    public function reserve(string $queue): ?array
    {
        return $this->driver()->reserve($queue, $this->retryAfter());
    }

    /**
     * @param  array{id: int, queue: string, payload: string, attempts: int, reserved?: string}  $job  A job reserve() returned
     */
    public function delete(array $job): void
    {
        $this->driver()->delete($job);
    }

    /**
     * Put a claimed job back, to run again after $delay seconds.
     *
     * @param  array{id: int, queue: string, payload: string, attempts: int, reserved?: string}  $job  A job reserve() returned
     */
    public function release(array $job, int $delay): void
    {
        $this->driver()->release($job, time() + max(0, $delay));
    }

    /**
     * Move a job that failed for good to the failed jobs table.
     *
     * @param  array{id: int, queue: string, payload: string, attempts: int, reserved?: string}  $job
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
            // In the same transaction, so with the database driver the job moves or stays whole.
            $this->delete($job);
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
                $this->driver()->push($row['queue'], $row['payload'], time());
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

    private function connection(): string
    {
        return $this->config['connection'] ?? 'database';
    }

    private function driver(): Driver
    {
        return $this->driver ??= match ($connection = $this->connection()) {
            'database' => new DatabaseDriver($this->db, $this->config['table'] ?? 'jobs'),
            'redis' => new RedisDriver($this->app->make(Redis::class), $this->db),
            default => throw new LogicException("Unknown queue connection [$connection]; use \"database\", \"redis\", or \"sync\"."),
        };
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
