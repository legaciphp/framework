<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Health\Health;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HealthTest extends TestCase
{
    private string $log;

    private function app(array $config = []): Application
    {
        $this->log = sys_get_temp_dir().'/legaci-health-'.bin2hex(random_bytes(4)).'.log';
        $app = Application::configure(basePath: sys_get_temp_dir().'/legaci-health-test')
            ->withRouting(health: '/up', ready: '/ready')
            ->create();
        config($config + [
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'cache' => ['store' => 'array'],
            'logging' => ['path' => $this->log],
        ]);

        return $app;
    }

    /**
     * @return array{int, mixed, \Symfony\Component\HttpFoundation\Response}
     */
    private function ready(Application $app): array
    {
        $response = $app->make(Kernel::class)->handle(Request::create('/ready'));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true), $response];
    }

    public function test_a_ready_app_says_which_checks_passed_and_is_never_cached(): void
    {
        [$status, $body, $response] = $this->ready($this->app());

        $this->assertSame([200, ['status' => 'ok', 'checks' => ['database' => 'ok', 'cache' => 'ok']]], [$status, $body]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_failing_check_answers_503_naming_it_and_logs_why_without_telling_the_caller(): void
    {
        $app = $this->app();
        $app->bootstrap();
        $health = $app->make(Health::class);
        $health->check('payments', fn () => throw new RuntimeException('Gateway at 10.0.4.2 timed out'));
        $health->check('search', fn (Connection $db) => $db->scalar('select 0') === 1);

        [$status, $body, $response] = $this->ready($app);

        $this->assertSame(503, $status);
        $this->assertSame(['status' => 'failing', 'checks' => ['database' => 'ok', 'cache' => 'ok', 'payments' => 'failing', 'search' => 'failing']], $body);
        $this->assertStringNotContainsString('10.0.4.2', (string) $response->getContent());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('Health check [payments] failed: Gateway at 10.0.4.2 timed out', $log);
        $this->assertStringContainsString('Health check [search] failed: It returned false.', $log);

        $health->forget('payments');
        $health->forget('search');
        $health->forget('database');
        $this->assertSame([200, ['status' => 'ok', 'checks' => ['cache' => 'ok']]], array_slice($this->ready($app), 0, 2));
    }

    public function test_a_redis_queue_is_checked_and_a_broken_database_fails_readiness_but_not_liveness(): void
    {
        $app = $this->app([
            'database' => ['driver' => 'sqlite', 'database' => '/nonexistent/dir/db.sqlite'],
            'queue' => ['connection' => 'redis'],
            'redis' => ['url' => 'redis://127.0.0.1:1', 'timeout' => 0.5],
        ]);

        [$status, $body] = $this->ready($app);

        $this->assertSame(503, $status);
        $this->assertSame(['database' => 'failing', 'cache' => 'ok', 'queue' => 'failing'], $body['checks']);
        $this->assertSame(200, $app->make(Kernel::class)->handle(Request::create('/up'))->getStatusCode(), 'A live worker stays live while what it depends on is down.');
    }

    public function test_a_reachable_redis_queue_passes(): void
    {
        if (! extension_loaded('redis') || ! ($url = getenv('LEGACI_TEST_REDIS'))) {
            $this->markTestSkipped('Set LEGACI_TEST_REDIS and install phpredis.');
        }

        [$status, $body] = $this->ready($this->app(['queue' => ['connection' => 'redis'], 'redis' => ['url' => $url]]));

        $this->assertSame([200, ['database' => 'ok', 'cache' => 'ok', 'queue' => 'ok']], [$status, $body['checks']]);
    }
}
