<?php

namespace Legaci\Queue;

use Closure;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Telemetry\Telemetry;
use Legaci\Tenancy\ForTenant;
use Legaci\Tenancy\Tenancy;
use OpenTelemetry\API\Trace\SpanKind;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Takes jobs off the queue and runs them, one at a time, in a booted app
 * that stays in memory. After each job it clears the job's state, as the
 * HTTP worker does after each request, so one job can't leak into the next.
 * SIGTERM and SIGINT let the running job finish before it stops.
 */
final class Worker
{
    private bool $stopping = false;

    public function __construct(private Application $app, private Queue $queue, private Telemetry $telemetry)
    {
    }

    /**
     * Work until stopped or a limit is hit, and return how many jobs ran.
     *
     * @param  list<string>  $queues  Queue names, checked in this order before each job
     * @param  Closure(string): void  $report  Gets a line for each job
     */
    public function work(
        array $queues,
        Closure $report,
        int $maxJobs = 0,
        int $maxTime = 0,
        bool $stopWhenEmpty = false,
        int $sleep = 1,
        int $memoryMb = 128,
    ): int {
        $this->stopping = false;
        $started = time();
        $ran = 0;
        $signals = function_exists('pcntl_async_signals');

        if ($signals) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }

        try {
            while (! $this->stopping) {
                $line = $this->runNext($queues);
                $this->telemetry->flushMetricsIfDue();

                if ($line === null) {
                    if ($stopWhenEmpty) {
                        break;
                    }

                    sleep(max(1, $sleep));
                } else {
                    $report($line);
                    $ran++;
                }

                if (($maxJobs > 0 && $ran >= $maxJobs) || ($maxTime > 0 && time() - $started >= $maxTime)) {
                    break;
                }

                if (memory_get_usage(true) >= $memoryMb * 1024 * 1024) {
                    $report("Stopping: the worker uses more than {$memoryMb} MB. Let your process manager start a new one.");
                    break;
                }
            }
        } finally {
            if ($signals) {
                pcntl_signal(SIGTERM, SIG_DFL);
                pcntl_signal(SIGINT, SIG_DFL);
            }
        }

        return $ran;
    }

    /**
     * Run the next due job on the first queue that has one, and describe
     * what happened, or return null when every queue is empty.
     *
     * @param  list<string>  $queues
     */
    public function runNext(array $queues): ?string
    {
        foreach ($queues as $name) {
            if (($job = $this->queue->reserve($name)) !== null) {
                return $this->process($job);
            }
        }

        return null;
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * @param  array{id: int, queue: string, payload: string, attempts: int, reserved?: string}  $job
     */
    private function process(array $job): string
    {
        $started = hrtime(true);
        $object = null;
        $label = "job #{$job['id']}";
        $span = $this->telemetry->tracing ? $this->telemetry->start("process {$job['queue']}", SpanKind::KIND_CONSUMER, [
            'messaging.system' => 'legaci',
            'messaging.operation.type' => 'process',
            'messaging.destination.name' => $job['queue'],
            'messaging.message.id' => (string) $job['id'],
            'legaci.job.attempt' => $job['attempts'],
        ]) : null;
        $scope = $span?->activate();
        $error = null;

        try {
            $object = @unserialize($job['payload']);

            if ($object instanceof Traced) {
                // Link to the span that queued it; a retry hours later stays out of that request's trace.
                $span?->addLink($this->telemetry->linked($object->context));
                $object = $object->job;
            }

            $tenant = null;

            if ($object instanceof ForTenant) {
                $tenant = $this->app->make(Tenancy::class)->findById($object->tenantId)
                    ?? throw new RuntimeException("Job #{$job['id']} was queued for tenant {$object->tenantId}, which no longer exists.");
                $object = $object->job;
            }

            if (! is_object($object) || $object instanceof \__PHP_Incomplete_Class) {
                $object = null;

                throw new RuntimeException("Job #{$job['id']} can't be unserialized; was its class renamed or removed?");
            }

            $label = $object::class." (#{$job['id']})";
            $span?->updateName($object::class)->setAttribute('legaci.job.class', $object::class);
            $tries = $this->tries($object);

            if ($job['attempts'] > $tries->times) {
                throw new RuntimeException("$label was claimed again after its last try, so it stopped or outlived queue.retry_after; it won't run again.");
            }

            $handle = fn () => $this->app->call([$object, 'handle']);
            $tenant === null ? $handle() : $this->app->make(Tenancy::class)->run($tenant, $handle);
            $this->queue->delete($job);

            return sprintf('Processed %s in %.1f ms', $label, (hrtime(true) - $started) / 1e6);
        } catch (Throwable $e) {
            $error = $e::class;
            $this->app->make(Handler::class)->report($e);

            if ($span !== null) {
                $this->telemetry->fail($span, $e);
            }

            if ($object !== null && $job['attempts'] < ($tries = $this->tries($object))->times) {
                $delay = $tries->backoff($job['attempts']);
                $this->queue->release($job, $delay);

                return "Retrying $label in {$delay}s after try {$job['attempts']} of {$tries->times}: {$e->getMessage()}";
            }

            $this->queue->fail($job, $e);

            if (is_object($object) && method_exists($object, 'failed')) {
                try {
                    $object->failed($e);
                } catch (Throwable $inner) {
                    $this->app->make(Handler::class)->report($inner);
                }
            }

            return "Failed $label: {$e->getMessage()}";
        } finally {
            $scope?->detach();
            $span?->end();

            if ($this->telemetry->metrics) {
                $this->telemetry->record('messaging.process.duration', (hrtime(true) - $started) / 1e9, [
                    'messaging.system' => 'legaci',
                    'messaging.operation.name' => 'process',
                    'messaging.destination.name' => $job['queue'],
                    'legaci.job.class' => is_object($object) ? $object::class : null,
                    'error.type' => $error,
                ]);
            }

            // The next job starts from the state the app booted with.
            $this->app->flushRequestState();

            if (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
                gc_collect_cycles();
            }
        }
    }

    private function tries(object $job): Tries
    {
        $attribute = (new ReflectionClass($job))->getAttributes(Tries::class)[0] ?? null;

        return $attribute?->newInstance() ?? new Tries(1);
    }
}
