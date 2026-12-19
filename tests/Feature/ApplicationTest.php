<?php

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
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

    protected function get(Application $app, string $uri): array
    {
        $response = $app->make(Kernel::class)->handle(Request::create($uri));

        return [$response->getStatusCode(), json_decode($response->getContent(), true) ?? $response->getContent()];
    }

    public function test_controllers_in_feature_folders_are_discovered_under_the_prefix(): void
    {
        $app = $this->createApplication();

        $this->assertSame([200, ['name' => 'Legaci', 'version' => Application::VERSION]], $this->get($app, '/v1'));
        $this->assertSame([200, ['id' => 42]], $this->get($app, '/v1/users/42'));
        $this->assertSame([404, ['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404]], $this->get($app, '/v1/users/abc'));
        $this->assertSame([404, ['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404]], $this->get($app, '/'));
        $this->assertSame('/v1/me', route('users.me', absolute: false));
        $this->assertSame('testing', $app->environment());
    }

    public function test_a_routes_file_and_the_health_check_work_alongside_controllers(): void
    {
        $app = $this->createApplication();

        $this->assertSame([200, 'pong'], $this->get($app, '/v1/ping'));
        $this->assertSame([200, ['status' => 'ok']], $this->get($app, '/up'));
    }

    public function test_the_field_case_setting_applies_to_input_and_output(): void
    {
        $app = $this->createApplication();
        $send = fn (string $body) => $app->make(Kernel::class)->handle(
            Request::create('/v1/notes', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body)
        );

        $created = $send('{"note_title":"Ship it","is_pinned":true}');
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('{"note_title":"Ship it","is_pinned":true}', $created->getContent());

        $invalid = $send('{"noteTitle":"Ship it"}');
        $this->assertSame(['note_title' => ['This field is required.']], json_decode($invalid->getContent(), true)['errors']);
    }

    public function test_command_classes_in_app_console_commands_are_discovered(): void
    {
        $console = $this->createApplication()->make(ConsoleKernel::class);

        $this->assertSame(0, $console->call('greet', ['name' => 'Ada', '--shout' => true]));
        $this->assertSame("HELLO ADA\n", $console->output());
    }
}
