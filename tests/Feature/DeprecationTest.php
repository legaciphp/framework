<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Deprecated;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Testing\MakesRequests;
use LogicException;
use PHPUnit\Framework\TestCase;

final class SearchController
{
    #[Get('/search', name: 'search.old')]
    #[Deprecated(since: '2026-12-01', sunset: '2027-06-30', link: 'https://example.com/changes/search')]
    public function old(): array
    {
        return [];
    }

    #[Get('/find', name: 'search.find')]
    public function find(): array
    {
        return [];
    }
}

#[Deprecated(since: '2026-11-01')]
final class LegacyController
{
    #[Get('/legacy', name: 'legacy')]
    public function index(): array
    {
        return [];
    }
}

final class ForgotImportController
{
    #[Get('/forgot', name: 'forgot')]
    #[\Deprecated]
    public function index(): array
    {
        return [];
    }
}

class DeprecationTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-deprecation-test');
        config(['app.versions' => ['v1' => ['deprecated' => '2026-10-01', 'sunset' => '2027-09-30'], 'v2' => []]]);
        $app->make(Router::class)->registerController(SearchController::class);
        $app->make(Router::class)->registerController(LegacyController::class);

        return $app;
    }

    public function test_a_deprecated_route_says_when_it_goes_away_and_where_to_read_more(): void
    {
        $this->get('/v2/search')
            ->assertOk()
            ->assertHeader('Deprecation', '@'.strtotime('2026-12-01 UTC'))
            ->assertHeader('Sunset', 'Wed, 30 Jun 2027 00:00:00 GMT')
            ->assertHeader('Link', '<https://example.com/changes/search>; rel="deprecation"; type="text/html"');

        $this->get('/v2/find')->assertHeaderMissing('Deprecation')->assertHeaderMissing('Link');
        $this->get('/v2/legacy')->assertHeader('Deprecation', '@'.strtotime('2026-11-01 UTC'))->assertHeaderMissing('Sunset');
        $this->get('/v2/nope')->assertNotFound()->assertHeaderMissing('Deprecation');
    }

    public function test_a_deprecated_route_in_a_deprecated_version_takes_the_earlier_dates(): void
    {
        // v1 was deprecated on 2026-10-01, before the route; the route's sunset comes first.
        $this->get('/v1/search')
            ->assertHeader('Deprecation', '@'.strtotime('2026-10-01 UTC'))
            ->assertHeader('Sunset', 'Wed, 30 Jun 2027 00:00:00 GMT');
        $this->get('/v1/find')->assertHeader('Sunset', 'Thu, 30 Sep 2027 00:00:00 GMT');
    }

    public function test_openapi_and_the_client_mark_it_with_its_dates(): void
    {
        $paths = json_decode(json_encode($this->app()->make(Generator::class)->generate('v2')), true)['paths'];
        $search = $paths['/v2/search']['get'];

        $this->assertTrue($search['deprecated']);
        $this->assertSame('2027-06-30', $search['x-sunset']);
        $this->assertSame('Deprecated since 2026-12-01, and removed on 2027-06-30. See https://example.com/changes/search.', $search['description']);
        $this->assertSame('Deprecated since 2026-11-01.', $paths['/v2/legacy']['get']['description']);
        $this->assertArrayNotHasKey('deprecated', $paths['/v2/find']['get']);
        $this->assertArrayNotHasKey('x-sunset', $paths['/v2/legacy']['get']);

        $this->assertSame('2027-06-30', json_decode(json_encode($this->app()->make(Generator::class)->generate('v1')), true)['paths']['/v1/search']['get']['x-sunset']);

        $this->assertStringContainsString(
            "   * @deprecated Deprecated since 2026-12-01, and removed on 2027-06-30. See https://example.com/changes/search.\n   */\n  async searchOld()",
            $this->app()->make(TypeScriptGenerator::class)->generate('v2'),
        );
    }

    public function test_a_closure_route_can_be_deprecated_and_bad_dates_are_refused(): void
    {
        $router = $this->app()->make(Router::class);
        $router->get('/ping', fn (): array => [])->deprecated('2026-12-01');
        $this->get('/ping')->assertHeader('Deprecation', '@'.strtotime('2026-12-01 UTC'));

        foreach ([['2026-13-01'], ['2026-12-01', '2026-11-01'], ['2026-12-01', null, 'javascript:alert(1)']] as $arguments) {
            try {
                new Deprecated(...$arguments);
                $this->fail('['.implode(', ', array_filter($arguments)).'] should be refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unimported_deprecated_attribute_is_refused_instead_of_ignored(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ForgotImportController has #[Deprecated]; import Legaci\Routing\Attributes\Deprecated to deprecate a route.');

        $this->app()->make(Router::class)->registerController(ForgotImportController::class);
    }
}
