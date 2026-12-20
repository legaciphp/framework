<?php

namespace Legaci\Schedule;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Legaci\Cache\Cache;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Tenancy\Tenancy;
use Legaci\Tenancy\Tenant;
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
 * A task with eachTenant runs for each tenant in turn; one tenant's failure
 * doesn't stop the others.
 */
final class Schedule
{
    /** A run that died keeps its task locked this long at most. */
    private const RUNNING_LOCK_SECONDS = 3600;

    /** @var array<class-string, Cron> */
    private array $tasks = [];

    /** @var array<class-string, true> */
    private array $eachTenant = [];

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

        $scheduled = $attribute->newInstance();
        $this->tasks[$class] = $scheduled->cron;

        if ($scheduled->eachTenant) {
            $this->eachTenant[$class] = true;
        } else {
            unset($this->eachTenant[$class]);
        }
    }

    /**
     * Whether $class runs once for every tenant.
     */
    public function runsForEachTenant(string $class): bool
    {
        return isset($this->eachTenant[$class]);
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
        // Locks are global, even if a task left a tenant set.
        $cache = $this->app->make(Cache::class)->shared();
        $minute = $now->format('YmdHi');
        $tenancy = $this->app->make(Tenancy::class);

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

            try {
                foreach (isset($this->eachTenant[$class]) ? $tenancy->all() : [null] as $tenant) {
                    $failed += $this->runTask($class, $cron, $tenant, $report) ? 0 : 1;
                }
            } catch (Throwable $e) {
                // Listing the tenants failed, so this task ran for none of them.
                $failed++;
                $this->app->make(Handler::class)->report($e);
                $report("Failed $class: {$e->getMessage()}");
            } finally {
                $cache->forget("legaci:schedule:$class:running");
            }
        }

        return $failed;
    }

    /**
     * Run one task, for $tenant if one is given, and say whether it worked.
     *
     * @param  class-string  $class
     * @param  Closure(string): void  $report
     */
    private function runTask(string $class, Cron $cron, ?Tenant $tenant, Closure $report): bool
    {
        $telemetry = $this->app->make(Telemetry::class);
        $name = $tenant === null ? $class : "$class for {$tenant->key}";
        $started = hrtime(true);
        $span = $telemetry->tracing ? $telemetry->start($class, SpanKind::KIND_INTERNAL, ['legaci.schedule.cron' => $cron->expression] + ($tenant === null ? [] : ['legaci.tenant' => $tenant->key])) : null;
        $scope = $span?->activate();

        try {
            $call = fn () => $this->app->call([$this->app->make($class), '__invoke']);
            $tenant === null ? $call() : $this->app->make(Tenancy::class)->run($tenant, $call);
            $report(sprintf('Ran %s in %.1f ms', $name, (hrtime(true) - $started) / 1e6));

            return true;
        } catch (Throwable $e) {
            $this->app->make(Handler::class)->report($e);

            if ($span !== null) {
                $telemetry->fail($span, $e);
            }

            $report("Failed $name: {$e->getMessage()}");

            return false;
        } finally {
            $scope?->detach();
            $span?->end();
            // The next task, or tenant, starts from the state the app booted with.
            $this->app->flushRequestState();
        }
    }
}
