<?php

namespace Tests\Feature;

use Legaci\Auth\Tokens;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Log\Logger;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use RuntimeException;

class LoggingTest extends TestCase
{
    use MakesRequests;

    private string $log;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir().'/legaci-log-'.bin2hex(random_bytes(4)).'/nested/app.log';
    }

    /**
     * @return list<string>
     */
    private function entries(): array
    {
        return is_file($this->log) ? file($this->log, FILE_IGNORE_NEW_LINES) : [];
    }

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-logging-test');
        config([
            'logging' => ['path' => $this->log, 'format' => 'json', 'requests' => true],
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        $app->make(Connection::class)->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text)');

        $router = $app->make(Router::class);
        $router->get('/notes', fn () => ['ok' => true])->name('notes.index');
        $router->get('/broken', fn () => throw new RuntimeException('Disk full'));
        $router->get('/gone', fn () => abort(410));
        $router->get('/me', fn () => ['ok' => true])->middleware('auth');

        return $app;
    }

    public function test_entries_are_lines_or_json_filtered_by_level_with_placeholders_filled(): void
    {
        $logger = new Logger($this->log, 'line', 'warning');
        $logger->info('Too quiet to keep.');
        $logger->warning('Payment {id} declined for {user}, retry {retry}.', ['id' => 42, 'user' => 'ada', 'retry' => false, 'tags' => ['a']]);

        [$line] = $this->entries();
        $this->assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2}T[\d:.]+[+-]\d{2}:\d{2}\] WARNING: Payment 42 declined for ada, retry false\. \{"id":42,"user":"ada","retry":false,"tags":\["a"\]\}$/', $line);

        (new Logger($this->log, 'json'))->error('Import failed', ['exception' => new RuntimeException('Bad row')]);
        $entry = json_decode($this->entries()[1], true);

        $this->assertSame(['error', 'Import failed', RuntimeException::class, 'Bad row'], [$entry['level'], $entry['message'], $entry['context']['exception']['class'], $entry['context']['exception']['message']]);
        $this->assertStringEndsWith('LoggingTest.php:'.(__LINE__ - 4), $entry['context']['exception']['at']);

        $this->expectException(InvalidArgumentException::class);
        new Logger($this->log, 'xml');
    }

    public function test_unexpected_exceptions_and_every_request_are_logged_but_http_errors_are_not_faults(): void
    {
        $token = $this->app()->make(Tokens::class)->issue(7);

        $this->get('/notes')->assertOk();
        $this->withoutContractChecks()->get('/broken')->assertStatus(500);
        $this->get('/gone')->assertStatus(410);
        $this->withToken($token)->get('/me')->assertOk();

        $entries = array_map(fn (string $line) => json_decode($line, true), $this->entries());
        $errors = array_values(array_filter($entries, fn (array $entry) => $entry['level'] === 'error'));
        $requests = array_values(array_filter($entries, fn (array $entry) => $entry['level'] === 'info'));

        $this->assertCount(1, $errors, 'Only the unexpected exception is an error; the 410 is an answer.');
        $this->assertSame('RuntimeException: Disk full', $errors[0]['message']);

        $this->assertSame(['GET /notes 200', 'GET /broken 500', 'GET /gone 410', 'GET /me 200'], array_map(fn (array $entry) => preg_replace('/ in [\d.]+ ms$/', '', $entry['message']), $requests));
        $this->assertSame(['notes.index', null], [$requests[0]['context']['route'], $requests[0]['context']['user']]);
        $this->assertSame(7, $requests[3]['context']['user'], 'The entry names the signed-in user.');
    }
}
