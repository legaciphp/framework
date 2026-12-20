<?php

namespace Legaci\Schedule;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Legaci\Cache\Cache;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\SpanKind;
use ReflectionClass;
use Throwable;

/**
 * The app's scheduled tasks: invokable #[Scheduled] classes that modules
 * list in $schedule, or that a service provider adds. `legaci schedule:run`,
 * run by cron every minute, runs the ones that are due.
 *
 * A task runs once a minute however many servers run schedule:run, and
 * never alongside its own previous run, using locks in the cache; keep the
 * cache on the database store when more than one server runs the schedule.
 */
final class Schedule
{
    /** A run that died keeps its task locked this long at most. */
    private const RUNNING_LOCK_SECONDS = 3600;

    /** @var array<class-string, Cron> */
    private array $tasks = [];

    public function __construct(private Application $app)
    {
    }

    /**
     * @param  class-string  $class  An invokable class with #[Scheduled]
     */
    public function add(string $class): void
    {
        $attribute = (new ReflectionClass($class))->getAttributes(Scheduled::class)[0]
            ?? throw new InvalidArgumentException("$class needs a #[Scheduled] attribute to be scheduled.");

        if (! method_exists($class, '__invoke')) {
            throw new InvalidArgumentException("$class needs an __invoke() method to be scheduled.");
        }

        $this->tasks[$class] = $attribute->newInstance()->cron;
    }

    /**
     * @return array<class-string, Cron>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }

    /**
     * Run every task due at $now, one after another, and return how many
     * failed. Each gets a line in $report.
     *
     * @param  Closure(string): void  $report
     */
    public function run(DateTimeImmutable $now, Closure $report): int
    {
        $failed = 0;
        $cache = $this->app->make(Cache::class);
        $minute = $now->format('YmdHi');
        $telemetry = $this->app->make(Telemetry::class);

        foreach ($this->tasks as $class => $cron) {
            if (! $cron->isDue($now)) {
                continue;
            }

            // Another server already started this minute's run.
            if ($cache->increment("legaci:schedule:$class:$minute", 120) > 1) {
                continue;
            }

            if ($cache->increment("legaci:schedule:$class:running", self::RUNNING_LOCK_SECONDS) > 1) {
                $report("Skipped $class: its previous run hasn't finished.");

                continue;
            }

            $started = hrtime(true);
            $span = $telemetry->tracing ? $telemetry->start($class, SpanKind::KIND_INTERNAL, ['legaci.schedule.cron' => $cron->expression]) : null;
            $scope = $span?->activate();

            try {
                $this->app->call([$this->app->make($class), '__invoke']);
                $report(sprintf('Ran %s in %.1f ms', $class, (hrtime(true) - $started) / 1e6));
            } catch (Throwable $e) {
                $failed++;
                $this->app->make(Handler::class)->report($e);

                if ($span !== null) {
                    $telemetry->fail($span, $e);
                }

                $report("Failed $class: {$e->getMessage()}");
            } finally {
                $scope?->detach();
                $span?->end();
                $cache->forget("legaci:schedule:$class:running");
                // The next task starts from the state the app booted with.
                $this->app->flushRequestState();
            }
        }

        return $failed;
    }
}
