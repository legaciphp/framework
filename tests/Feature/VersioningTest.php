<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Http\RateLimit;
use Legaci\OpenApi\Generator;
use Legaci\Routing\ApiVersion;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Since;
use Legaci\Routing\Attributes\Until;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Testing\MakesRequests;
use LogicException;
use PHPUnit\Framework\TestCase;

final class VersionedNoteV1
{
    public function __construct(public int $id, public string $title)
    {
    }
}

final class VersionedNote
{
    public function __construct(public int $id, public string $heading, public bool $pinned)
    {
    }
}

final class VersionedNoteController
{
    /** Read a note, the v1 way. */
    #[Get('/notes/{id}', name: 'notes.show', errors: [404]), Until('v1')]
    public function showV1(int $id): VersionedNoteV1
    {
        $id === 0 && abort(404, 'No such note.');

        return new VersionedNoteV1($id, "Note $id");
    }

    /** Read a note. */
    #[Get('/notes/{id}', name: 'notes.show'), Since('v2')]
    public function show(int $id, ApiVersion $version): VersionedNote
    {
        return new VersionedNote($id, "Note $id", pinned: $version->atLeast('v3'));
    }

    #[Get('/limited', name: 'limited'), RateLimit(2, per: 60)]
    public function limited(): array
    {
        return [];
    }

    #[Get('/limited-unnamed'), RateLimit(2, per: 60)]
    public function limitedUnnamed(): array
    {
        return [];
    }

    #[Get('/tags', name: 'tags.index')]
    public function tags(ApiVersion $version): array
    {
        return ['version' => $version->name];
    }
}

#[Since('v3')]
final class VersionedSearchController
{
    #[Get('/search', name: 'search')]
    public function __invoke(): array
    {
        return ['results' => []];
    }
}

class VersioningTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-versioning-test');
        config(['app.versions' => ['v1' => ['deprecated' => '2026-06-01', 'sunset' => '2027-06-30'], 'v2' => [], 'v3' => []]]);
        $router = $app->make(Router::class);
        $router->get('/health', fn () => ['status' => 'ok'])->name('health');
        $router->group(['prefix' => '/api', 'versioned' => true], function (Router $router) {
            $router->registerController(VersionedNoteController::class);
            $router->group(['prefix' => '/find'], fn (Router $router) => $router->registerController(VersionedSearchController::class));
        });

        return $app;
    }

    public function test_each_version_serves_its_own_actions_under_its_prefix(): void
    {
        $this->assertSame(['id' => 5, 'title' => 'Note 5'], $this->get('/api/v1/notes/5')->assertOk()->json());
        $this->assertSame(['id' => 5, 'heading' => 'Note 5', 'pinned' => false], $this->get('/api/v2/notes/5')->assertOk()->json());
        $this->assertSame(['id' => 5, 'heading' => 'Note 5', 'pinned' => true], $this->get('/api/v3/notes/5')->assertOk()->json());
        $this->assertSame(['version' => 'v1'], $this->get('/api/v1/tags')->assertOk()->json());
        $this->assertSame(['version' => 'v3'], $this->get('/api/v3/tags')->assertOk()->json());

        // The version goes after the versioned group's prefix, before the inner one.
        $this->get('/api/v3/find/search')->assertOk();
        $this->get('/api/v2/find/search')->assertNotFound();
        $this->get('/api/find/v3/search')->assertNotFound();
        $this->get('/api/notes/5')->assertNotFound();
        $this->get('/health')->assertOk();

        $this->assertSame('http://localhost/api/v3/notes/5', $this->url('notes.show', ['id' => 5]), 'A name without a version is the latest.');
        $this->assertSame('http://localhost/api/v1/notes/5', $this->url('v1.notes.show', ['id' => 5]));
    }

    public function test_a_deprecated_version_says_so_and_when_it_goes_away_even_in_errors(): void
    {
        foreach ([$this->get('/api/v1/notes/5')->assertOk(), $this->get('/api/v1/notes/0')->assertNotFound()] as $response) {
            $response->assertHeader('Deprecation', '@'.strtotime('2026-06-01 UTC'));
            $response->assertHeader('Sunset', 'Wed, 30 Jun 2027 00:00:00 GMT');
        }

        // Every version of a route shares its rate limit, named or not.
        foreach (['/api/limited', '/api/limited-unnamed'] as $path) {
            $this->get(str_replace('/api', '/api/v1', $path))->assertOk();
            $this->get(str_replace('/api', '/api/v2', $path))->assertOk();
            $this->get(str_replace('/api', '/api/v3', $path))->assertStatus(429);
        }

        $this->get('/api/v2/notes/5')->assertHeaderMissing('Deprecation')->assertHeaderMissing('Sunset');
        $this->get('/health')->assertHeaderMissing('Deprecation');
    }

    public function test_each_version_has_its_own_document_and_client_with_the_same_operation_names(): void
    {
        $generator = $this->app()->make(Generator::class);
        $v1 = json_decode(json_encode($generator->generate('v1')), true);
        $latest = json_decode(json_encode($generator->generate()), true);

        $this->assertSame(['/health', '/api/v1/notes/{id}', '/api/v1/limited', '/api/v1/limited-unnamed', '/api/v1/tags'], array_keys($v1['paths']));
        $this->assertSame(['/health', '/api/v3/notes/{id}', '/api/v3/limited', '/api/v3/limited-unnamed', '/api/v3/tags', '/api/v3/find/search'], array_keys($latest['paths']));
        $this->assertSame(['v1', 'v3'], [$v1['info']['version'], $latest['info']['version']]);

        $show = $v1['paths']['/api/v1/notes/{id}']['get'];
        $this->assertSame(['notes.show', true], [$show['operationId'], $show['deprecated']]);
        $this->assertSame('#/components/schemas/VersionedNoteV1', $show['responses']['200']['content']['application/json']['schema']['$ref']);
        $this->assertArrayNotHasKey('deprecated', $v1['paths']['/health']['get'], 'Unversioned routes are not deprecated.');
        $this->assertSame('notes.show', $latest['paths']['/api/v3/notes/{id}']['get']['operationId']);
        $this->assertArrayNotHasKey('deprecated', $latest['paths']['/api/v3/notes/{id}']['get']);

        $client = $this->app()->make(TypeScriptGenerator::class)->generate('v1');
        $this->assertStringContainsString("   * Read a note, the v1 way.\n   * GET /api/v1/notes/{id}\n   * @deprecated This API version is deprecated since 2026-06-01, and removed on 2027-06-30. Move to a newer version.\n   */\n  async notesShow(id: number): Promise<VersionedNoteV1>", $client);
        $this->assertStringContainsString('async notesShow(id: number): Promise<VersionedNote>', $this->app()->make(TypeScriptGenerator::class)->generate('v2'));

        $this->expectExceptionMessage("API version [v9] isn't in app.versions (v1, v2, v3).");
        $generator->generate('v9');
    }

    public function test_routes_that_name_versions_the_app_does_not_have_fail_at_boot(): void
    {
        $app = $this->app();
        config(['app.versions' => []]);
        $router = new Router($app, $app->make(\Legaci\Http\Middleware::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Route [/search] has #[Since] or #[Until], but app.versions lists no API versions.');
        $router->registerController(VersionedSearchController::class);
    }
}
