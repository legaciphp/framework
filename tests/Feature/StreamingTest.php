<?php

namespace Tests\Feature;

use Generator;
use Legaci\Auth\Auth;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\OpenApi\Generator as OpenApi;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportProgress
{
    public function __construct(public int $rowsDone, public string $stage)
    {
    }
}

class StreamingTest extends TestCase
{
    use MakesRequests;

    private string $log;

    protected function createApplication(): Application
    {
        $this->log = sys_get_temp_dir().'/legaci-streaming-'.bin2hex(random_bytes(4)).'.log';
        $app = new Application(sys_get_temp_dir().'/legaci-streaming-test');
        config([
            'app.field_case' => 'snake',
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => $this->log],
        ]);
        $db = $app->make(Connection::class);
        $db->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text)');
        $db->execute('create table imports (id integer primary key, rows integer not null)');
        $db->insert('imports', ['id' => 3, 'rows' => 250]);

        $router = $app->make(Router::class);
        $router->get('/imports/{id}/progress', #[ListOf(ImportProgress::class)] function (int $id, Connection $db): Generator {
            yield new ImportProgress(0, 'started');
            // Runs while the response is being sent: the request's user and services are still there,
            // even for code that looks them up rather than having them injected.
            $rows = (int) $db->scalar('select rows from imports where id = ?', [$id]);
            yield 'progress' => new ImportProgress($rows, 'checked by user '.app(Auth::class)->id());
            yield 'done' => new ImportProgress($rows, 'done');
        })->middleware('auth');
        $router->get('/imports/{id}/broken', #[ListOf(ImportProgress::class)] function (): Generator {
            yield new ImportProgress(0, 'started');

            throw new RuntimeException('Disk full on import-7');
        });
        $router->get('/whoami', fn (Auth $auth) => ['id' => $auth->id()]);

        return $app;
    }

    public function test_events_go_out_in_order_with_their_names_while_the_request_is_still_signed_in(): void
    {
        $response = $this->actingAs(7)->get('/imports/3/progress')->assertOk();

        $this->assertSame('text/event-stream', $response->response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-cache', (string) $response->response->headers->get('Cache-Control'));
        $this->assertSame([
            ['event' => null, 'data' => ['rows_done' => 0, 'stage' => 'started']],
            ['event' => 'progress', 'data' => ['rows_done' => 250, 'stage' => 'checked by user 7']],
            ['event' => 'done', 'data' => ['rows_done' => 250, 'stage' => 'done']],
        ], $response->events());
        $this->assertStringStartsWith("data: {\"rows_done\":0,\"stage\":\"started\"}\n\nevent: progress\ndata: ", (string) $response->response->getContent());

        $this->assertFalse($this->app()->make(Auth::class)->check(), 'Once the stream ends, its request is forgotten.');
    }

    public function test_an_exception_mid_stream_becomes_an_error_event_and_is_logged(): void
    {
        $response = $this->withoutContractChecks()->get('/imports/3/broken')->assertOk();

        $this->assertSame([
            ['event' => null, 'data' => ['rows_done' => 0, 'stage' => 'started']],
            ['event' => 'error', 'data' => ['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500]],
        ], $response->events());
        $this->assertStringContainsString('RuntimeException: Disk full on import-7', (string) file_get_contents($this->log));

        try {
            $response->assertMatchesOpenApi();
            $this->fail('An error event breaks the contract, as a 500 would.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('The stream ended with an error event', $e->getMessage());
        }
    }

    public function test_the_openapi_document_types_each_events_data(): void
    {
        $operation = $this->app()->make(OpenApi::class)->generate()['paths']['/imports/{id}/progress']['get'];

        $this->assertSame(
            ['schema' => ['type' => 'string'], 'x-item-schema' => ['$ref' => '#/components/schemas/ImportProgress']],
            $operation['responses']['200']['content']['text/event-stream'],
        );
    }

    public function test_a_stream_that_is_never_sent_doesnt_leak_its_user_into_the_next_request(): void
    {
        $this->actingAs(7);
        $kernel = $this->app()->make(Kernel::class);
        $token = $this->defaultHeaders['Authorization'];

        $kernel->handle(Request::create('/imports/3/progress', server: ['HTTP_AUTHORIZATION' => $token]));
        $next = $kernel->handle(Request::create('/whoami'));

        $this->assertSame('{"id":null}', $next->getContent());
    }
}
