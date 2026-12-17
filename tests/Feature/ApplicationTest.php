<?php

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Foundation\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Boots a minimal application the way the legaci/legaci starter app does.
 */
class ApplicationTest extends TestCase
{
    protected function createApplication(): Application
    {
        return require __DIR__.'/../Fixtures/app/bootstrap/app.php';
    }

    public function test_the_root_endpoint_answers_json_from_config(): void
    {
        $app = $this->createApplication();
        $kernel = $app->make(Kernel::class);

        $response = $kernel->handle(Request::create('/'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(config('app.name'), json_decode($response->getContent(), true)['name']);
        $this->assertSame('{"status":"ok"}', $kernel->handle(Request::create('/up'))->getContent());
        $this->assertSame('testing', $app->environment());
        $this->assertSame('http://localhost/', route('home'));
    }

    public function test_closure_commands_from_routes_console_run(): void
    {
        $artisan = $this->createApplication()->make(ConsoleKernel::class);

        $this->assertSame(0, $artisan->call('inspire'));
        $this->assertStringContainsString('Simplicity is the ultimate sophistication', $artisan->output());
    }
}
