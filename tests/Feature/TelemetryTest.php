<?php

namespace Tests\Feature;

use ArrayObject;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Queue\Queue;
use Legaci\Queue\Worker;
use Legaci\Routing\Router;
use Legaci\Schedule\Schedule;
use Legaci\Schedule\Scheduled;
use Legaci\Telemetry\Telemetry;
use Legaci\Testing\MakesRequests;
use Legaci\Webhooks\DeliverWebhook;
use Legaci\Webhooks\Webhook;
use Legaci\Webhooks\Webhooks;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ArchiveNote
{
    public function __construct(public int $id)
    {
    }

    public function handle(Connection $db): void
    {
        $db->execute('update notes set body = ? where id = ?', ['archived', $this->id]);
    }
}

final class FailsToArchive
{
    public function handle(): void
    {
        throw new RuntimeException('Archive is read-only.');
    }
}

#[Webhook('note.archived')]
final class NoteArchived
{
    public function __construct(public int $noteId)
    {
    }
}

#[Scheduled(every: 'minute')]
final class CountNotes
{
    public function __invoke(Connection $db): void
    {
        $db->scalar('select count(*) from notes');
    }
}

class TelemetryTest extends TestCase
{
    use MakesRequests;

    /** @var ArrayObject<int, ImmutableSpan> Spans as they finish */
    private ArrayObject $finished;

    /** Replaces the tracing-only telemetry when set before the app is made */
    private ?Telemetry $telemetry = null;

    /** @var list<array<string, string>> Headers of each webhook sent */
    private array $sent = [];

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-telemetry-test');
        $this->finished = new ArrayObject();
        $exporter = new InMemoryExporter($this->finished);
        $app->instance(Telemetry::class, $this->telemetry ?? new Telemetry(new TracerProvider(new SimpleSpanProcessor($exporter)), propagator: TraceContextPropagator::getInstance()));
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => '/dev/null'],
            'queue' => ['connection' => 'database'],
            'webhooks' => ['allow_private_networks' => true],
        ]);
        $app->make(Connection::class)->pdo()->exec("
            create table notes (id integer primary key, body text not null);
            insert into notes values (7, 'secret plans');
            create table jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, attempts integer not null default 0, available_at integer not null, reserved_at integer, created_at integer not null);
            create table failed_jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null);
            create table cache_entries (name varchar(255) primary key, value text not null, expires_at integer);
        ");
        $app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options) {
            $this->sent[] = $options['normalized_headers'];

            return new MockResponse('', ['http_code' => 204]);
        }));

        $router = $app->make(Router::class);
        $router->get('/notes/{id}', fn (int $id, Connection $db) => $db->selectOne('select body from notes where id = ?', [$id]))->name('notes.show');
        $router->get('/slow', function () {
            usleep(20_000);

            return ['ok' => true];
        });
        $router->post('/notes/{id}/archive', fn (int $id, Queue $queue) => ['job' => $queue->push(new ArchiveNote($id))]);
        $router->get('/notes/{id}/watch', function (int $id, Connection $db): \Generator {
            yield ['watching' => $id];
            usleep(20_000);
            yield $db->selectOne('select body from notes where id = ?', [$id]);
        });
        $router->get('/broken', fn () => throw new RuntimeException('Disk full'));

        return $app;
    }

    /**
     * @return array<string, ImmutableSpan> Spans finished since the last call, by name or, for queries, by SQL
     */
    private function spans(): array
    {
        $spans = [];
        foreach ($this->finished->exchangeArray([]) as $span) {
            $spans[$span->getAttributes()->get('db.query.text') ?? $span->getName()] = $span;
        }

        return $spans;
    }

    public function test_a_request_continues_the_callers_trace_with_its_queries_nested_and_leaves_no_span_behind(): void
    {
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $this->get('/notes/7', headers: ['traceparent' => "00-$traceId-00f067aa0ba902b7-01"])->assertOk();

        ['GET /notes/{id}' => $request, 'select body from notes where id = ?' => $query] = $this->spans();
        $this->assertSame(SpanKind::KIND_SERVER, $request->getKind());
        $this->assertSame($traceId, $request->getTraceId());
        $this->assertSame('00f067aa0ba902b7', $request->getParentSpanId());
        $this->assertSame(['http.request.method' => 'GET', 'url.path' => '/notes/7', 'legaci.route.name' => 'notes.show', 'http.response.status_code' => 200, 'http.route' => '/notes/{id}'], array_diff_key($request->getAttributes()->toArray(), array_flip(['url.scheme', 'server.address', 'user_agent.original'])));
        $this->assertSame(StatusCode::STATUS_UNSET, $request->getStatus()->getCode());

        $this->assertSame(SpanKind::KIND_CLIENT, $query->getKind());
        $this->assertSame($request->getSpanId(), $query->getParentSpanId());
        $this->assertSame('SELECT', $query->getName());
        $this->assertSame('sqlite', $query->getAttributes()->get('db.system.name'));
        $this->assertStringNotContainsString('7', json_encode($query->getAttributes()->toArray()), 'Bound values stay out of spans.');

        $this->assertFalse(Span::getCurrent()->getContext()->isValid(), 'The request span is no longer active.');

        $this->get('/notes/7');
        $next = $this->spans()['GET /notes/{id}'];
        $this->assertNotSame($traceId, $next->getTraceId(), 'The next request in the worker starts its own trace.');
        $this->assertFalse($next->getParentContext()->isValid());
    }

    public function test_a_streamed_request_lasts_until_its_last_event_with_its_queries_nested(): void
    {
        $this->assertCount(2, $this->get('/notes/7/watch')->events());

        ['GET /notes/{id}/watch' => $request, 'select body from notes where id = ?' => $query] = $this->spans();
        $this->assertSame($request->getSpanId(), $query->getParentSpanId(), 'Work done while streaming nests under the request.');
        $this->assertGreaterThanOrEqual(20_000_000, $request->getEndEpochNanos() - $request->getStartEpochNanos(), 'The span ends with the stream.');
        $this->assertSame(200, $request->getAttributes()->get('http.response.status_code'));
        $this->assertFalse(Span::getCurrent()->getContext()->isValid(), 'No span stays active after the stream.');
    }

    public function test_a_5xx_marks_the_request_span_failed_but_a_4xx_does_not(): void
    {
        $this->withoutContractChecks()->get('/broken')->assertStatus(500);
        $broken = $this->spans()['GET /broken'];
        $this->assertSame(StatusCode::STATUS_ERROR, $broken->getStatus()->getCode());
        $this->assertSame('exception', $broken->getEvents()[0]->getName());
        $this->assertSame('Disk full', $broken->getEvents()[0]->getAttributes()->get('exception.message'));

        $this->get('/nowhere')->assertStatus(404);
        $missing = $this->spans()['GET'];
        $this->assertSame(404, $missing->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::STATUS_UNSET, $missing->getStatus()->getCode());
        $this->assertSame([], $missing->getEvents());
    }

    public function test_each_job_gets_its_own_trace_linked_to_the_request_that_queued_it_with_its_work_nested(): void
    {
        $app = $this->app();
        $this->withoutContractChecks()->post('/notes/7/archive');
        ['POST /notes/{id}/archive' => $request, 'send default' => $send] = $this->spans();
        $this->assertSame(SpanKind::KIND_PRODUCER, $send->getKind());
        $this->assertSame($request->getSpanId(), $send->getParentSpanId(), 'Queueing is part of the request.');
        $this->assertSame([ArchiveNote::class, '1'], [$send->getAttributes()->get('legaci.job.class'), $send->getAttributes()->get('messaging.message.id')]);
        $app->make(Queue::class)->push(new FailsToArchive());
        $app->make(Webhooks::class)->send('https://hooks.example.com/in', 'shh', new NoteArchived(7));
        $this->finished->exchangeArray([]);

        $app->make(Worker::class)->work(['default'], fn () => null, stopWhenEmpty: true);
        $spans = $this->spans();

        $archive = $spans[ArchiveNote::class];
        $this->assertSame(SpanKind::KIND_CONSUMER, $archive->getKind());
        $this->assertFalse($archive->getParentContext()->isValid());
        $this->assertCount(1, $archive->getLinks());
        $this->assertSame([$request->getTraceId(), $send->getSpanId()], [$archive->getLinks()[0]->getSpanContext()->getTraceId(), $archive->getLinks()[0]->getSpanContext()->getSpanId()], 'The job links back to where it was queued.');
        $this->assertSame(['default', '1', 1], [$archive->getAttributes()->get('messaging.destination.name'), $archive->getAttributes()->get('messaging.message.id'), $archive->getAttributes()->get('legaci.job.attempt')]);
        $this->assertSame($archive->getSpanId(), $spans['update notes set body = ? where id = ?']->getParentSpanId());

        $this->assertSame(StatusCode::STATUS_ERROR, $spans[FailsToArchive::class]->getStatus()->getCode());
        $this->assertNotSame($archive->getTraceId(), $spans[FailsToArchive::class]->getTraceId());

        $delivery = $spans[DeliverWebhook::class];
        $this->assertSame(SpanKind::KIND_CLIENT, $spans['POST']->getKind());
        $this->assertSame($delivery->getSpanId(), $spans['POST']->getParentSpanId());
        $this->assertSame(['hooks.example.com', 'note.archived', 204], [$spans['POST']->getAttributes()->get('server.address'), $spans['POST']->getAttributes()->get('legaci.webhook.event'), $spans['POST']->getAttributes()->get('http.response.status_code')]);
        $this->assertArrayNotHasKey('traceparent', $this->sent[0], "A receiver isn't part of this trace.");
    }

    public function test_a_scheduled_task_runs_in_its_own_span(): void
    {
        $schedule = $this->app()->make(Schedule::class);
        $schedule->add(CountNotes::class);
        $schedule->run(new \DateTimeImmutable('2026-12-21 03:07'), fn () => null);

        $spans = $this->spans();
        $this->assertSame('* * * * *', $spans[CountNotes::class]->getAttributes()->get('legaci.schedule.cron'));
        $this->assertSame($spans[CountNotes::class]->getSpanId(), $spans['select count(*) from notes']->getParentSpanId());
    }

    public function test_requests_jobs_and_queries_are_counted_and_timed_even_with_tracing_off(): void
    {
        $exporter = new MetricExporter();
        $this->telemetry = $telemetry = new Telemetry(new NoopTracerProvider(), MeterProvider::builder()->addReader(new ExportingReader($exporter))->build());

        $this->get('/notes/7');
        $this->get('/notes/7');
        $this->withoutContractChecks()->get('/slow');
        $this->withoutContractChecks()->get('/broken');
        $this->get('/nowhere/at/all');
        $this->app()->make(Queue::class)->push(new ArchiveNote(7));
        $this->app()->make(Queue::class)->push(new FailsToArchive());
        $this->app()->make(Worker::class)->work(['default'], fn () => null, stopWhenEmpty: true);
        $this->assertSame([], $this->spans(), 'No spans with tracing off.');
        $this->assertSame([], $exporter->collect(), 'Metrics wait for an export.');
        $telemetry->flushMetrics();

        $metrics = [];
        foreach ($exporter->collect() as $metric) {
            $this->assertSame('s', $metric->unit);
            foreach ($metric->data->dataPoints as $point) {
                $attributes = $point->attributes->toArray();
                ksort($attributes);
                $metrics[$metric->name][] = [$attributes, $point->count, $point->sum, $point->explicitBounds];
            }
        }
        $counts = fn (string $name) => array_map(fn (array $point) => [$point[0], $point[1]], $metrics[$name]);

        $this->assertSame([
            [['http.request.method' => 'GET', 'http.response.status_code' => 200, 'http.route' => '/notes/{id}', 'url.scheme' => 'http'], 2],
            [['http.request.method' => 'GET', 'http.response.status_code' => 200, 'http.route' => '/slow', 'url.scheme' => 'http'], 1],
            [['error.type' => '500', 'http.request.method' => 'GET', 'http.response.status_code' => 500, 'http.route' => '/broken', 'url.scheme' => 'http'], 1],
            [['http.request.method' => 'GET', 'http.response.status_code' => 404, 'url.scheme' => 'http'], 1],
        ], $counts('http.server.request.duration'), "A path that matches no route isn't recorded, so stray paths can't add series.");
        $this->assertEqualsWithDelta(0.02, $metrics['http.server.request.duration'][1][2], 0.015, 'Durations are in seconds.');
        $this->assertSame([0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10], $metrics['http.server.request.duration'][0][3]);

        $job = ['messaging.destination.name' => 'default', 'messaging.operation.name' => 'process', 'messaging.system' => 'legaci'];
        $this->assertSame([
            [['legaci.job.class' => ArchiveNote::class] + $job, 1],
            [['error.type' => RuntimeException::class, 'legaci.job.class' => FailsToArchive::class] + $job, 1],
        ], $counts('messaging.process.duration'));

        // Including the queue's own queries; by operation, never by SQL, so each query isn't its own series.
        $queries = array_column(array_column($metrics['db.client.operation.duration'], 0), null, 'db.operation.name');
        ksort($queries);
        $this->assertSame(['DELETE', 'INSERT', 'SELECT', 'UPDATE'], array_keys($queries));
        $this->assertSame(['db.namespace' => ':memory:', 'db.operation.name' => 'SELECT', 'db.system.name' => 'sqlite'], $queries['SELECT']);
        $this->assertSame([0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 5, 10], $metrics['db.client.operation.duration'][0][3]);
    }

    public function test_a_long_running_worker_exports_metrics_once_its_interval_passes(): void
    {
        $exporter = new MetricExporter();
        $telemetry = new Telemetry(new NoopTracerProvider(), MeterProvider::builder()->addReader(new ExportingReader($exporter))->build());
        $_SERVER['OTEL_METRIC_EXPORT_INTERVAL'] = '50';

        try {
            $telemetry->flushMetricsIfDue();
            usleep(60_000);
            $telemetry->flushMetricsIfDue();
            $telemetry->record('http.server.request.duration', 0.01, ['http.request.method' => 'GET']);
            $telemetry->flushMetricsIfDue();
            $this->assertSame([], $exporter->collect(), 'It just exported, so it waits for the next interval.');

            usleep(60_000);
            $telemetry->flushMetricsIfDue();
            $this->assertSame(['http.server.request.duration'], array_map(fn ($metric) => $metric->name, $exporter->collect()));
        } finally {
            unset($_SERVER['OTEL_METRIC_EXPORT_INTERVAL']);
        }
    }

    public function test_without_an_sdk_telemetry_is_off(): void
    {
        $telemetry = new Telemetry();
        $this->assertFalse($telemetry->tracing);
        $this->assertFalse($telemetry->metrics);
        $telemetry->flushMetrics();
    }
}
