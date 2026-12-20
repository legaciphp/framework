<?php

namespace Legaci\Telemetry;

use Legaci\Core\Application;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Throwable;

/**
 * The framework's OpenTelemetry traces and metrics. Legaci depends only on
 * the OpenTelemetry API; an app turns telemetry on by installing the SDK and
 * an exporter, which replace the global no-op providers. Whether tracing
 * and metrics are on is decided once, when the worker boots, and every hook
 * checks $tracing or $metrics before doing anything, so an app without the
 * SDK pays one boolean check per hook.
 */
final class Telemetry
{
    public readonly bool $tracing;

    public readonly bool $metrics;

    /** Whether either is on: the one check a hot path makes when both are off. */
    public readonly bool $on;

    /** When a long-running worker last exported metrics, shared by every app in the process like the SDK's meter provider */
    private static int $lastFlush = 0;

    private ?TracerInterface $tracer = null;

    /** @var array<string, HistogramInterface> By metric name */
    private array $histograms = [];

    private MeterProviderInterface $meterProvider;

    private TextMapPropagatorInterface $propagator;

    public function __construct(
        ?TracerProviderInterface $tracerProvider = null,
        ?MeterProviderInterface $meterProvider = null,
        ?TextMapPropagatorInterface $propagator = null,
    ) {
        $tracerProvider ??= Globals::tracerProvider();
        $this->meterProvider = $meterProvider ?? Globals::meterProvider();
        $this->propagator = $propagator ?? Globals::propagator();
        $this->tracing = ! $tracerProvider instanceof NoopTracerProvider;
        $this->metrics = ! $this->meterProvider instanceof NoopMeterProvider;

        if ($this->tracing) {
            $this->tracer = $tracerProvider->getTracer('legaci', Application::VERSION);
        }

        $this->on = $this->tracing || $this->metrics;

        if ($this->metrics) {
            $meter = $this->meterProvider->getMeter('legaci', Application::VERSION);
            // OpenTelemetry's standard metrics, with its advised buckets; each one's count is how many there were.
            $seconds = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];

            foreach ([
                'http.server.request.duration' => ['Duration of HTTP server requests.', $seconds],
                'messaging.process.duration' => ['Duration of processing queued jobs.', $seconds],
                'db.client.operation.duration' => ['Duration of database queries.', [0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 5, 10]],
            ] as $name => [$description, $buckets]) {
                $this->histograms[$name] = $meter->createHistogram($name, 's', $description, ['ExplicitBucketBoundaries' => $buckets]);
            }
        }
    }

    /**
     * Start a span, a child of the active span unless $parent says otherwise.
     * Call it only when $tracing; it does not activate the span.
     *
     * @param  non-empty-string  $name
     * @param  SpanKind::KIND_*  $kind
     * @param  array<non-empty-string, bool|int|float|string|null>  $attributes
     */
    public function start(string $name, int $kind, array $attributes = [], ?ContextInterface $parent = null): SpanInterface
    {
        assert($this->tracer !== null);

        return $this->tracer->spanBuilder($name)->setSpanKind($kind)->setAttributes($attributes)->setParent($parent)->startSpan();
    }

    /**
     * The trace context a caller sent, such as in a traceparent header, to
     * use as a span's parent.
     *
     * @param  array<string, list<string|null>>  $headers  Header values by lowercase name
     */
    public function extract(array $headers): ContextInterface
    {
        return $this->propagator->extract(array_map(fn (array $values) => implode(',', $values), $headers));
    }

    /**
     * The trace context headers that identify a span, such as traceparent,
     * to store with work that runs later, like a queued job.
     *
     * @return array<string, string>
     */
    public function inject(SpanInterface $span): array
    {
        $carrier = [];
        $this->propagator->inject($carrier, null, $span->storeInContext(Context::getCurrent()));

        return $carrier;
    }

    /**
     * The span that trace context headers from inject() identify, to link to.
     *
     * @param  array<string, string>  $carrier
     */
    public function linked(array $carrier): SpanContextInterface
    {
        return Span::fromContext($this->propagator->extract($carrier))->getContext();
    }

    /**
     * Mark a span as failed by an exception.
     */
    public function fail(SpanInterface $span, Throwable $e): void
    {
        $span->recordException($e)->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
    }

    /**
     * Record how long a request, job, or query took, by its metric:
     * http.server.request.duration, messaging.process.duration, or
     * db.client.operation.duration. Call it only when $metrics.
     *
     * @param  array<non-empty-string, int|string|null>  $attributes
     */
    public function record(string $metric, float $seconds, array $attributes): void
    {
        $this->histograms[$metric]->record($seconds, $attributes);
    }

    /**
     * Export the metrics recorded so far. PHP's SDK exports metrics only
     * when told to or when the process ends, so a long-running worker calls
     * flushMetricsIfDue() between requests or jobs.
     */
    public function flushMetrics(): void
    {
        if ($this->metrics && method_exists($this->meterProvider, 'forceFlush')) {
            $this->meterProvider->forceFlush();
        }
    }

    /**
     * Export metrics when OTEL_METRIC_EXPORT_INTERVAL milliseconds (60
     * seconds by default) have passed since the last export. Call it when
     * no client is waiting, such as after a response is sent.
     */
    public function flushMetricsIfDue(): void
    {
        if (! $this->metrics) {
            return;
        }

        $now = hrtime(true);
        $every = (int) ($_SERVER['OTEL_METRIC_EXPORT_INTERVAL'] ?? getenv('OTEL_METRIC_EXPORT_INTERVAL') ?: 60000) * 1_000_000;

        if (self::$lastFlush === 0) {
            self::$lastFlush = $now;
        } elseif ($now - self::$lastFlush >= $every) {
            $this->flushMetrics();
            self::$lastFlush = $now;
        }
    }
}
