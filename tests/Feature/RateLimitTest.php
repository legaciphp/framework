<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Http\RateLimit;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;

final class LimitedController
{
    #[Post('/login', name: 'login')]
    #[RateLimit(3, per: 'day')]
    public function login(): void
    {
    }

    #[Get('/exports', middleware: 'auth')]
    #[RateLimit(2, per: 'day', bucket: 'exports')]
    public function exports(): void
    {
    }

    #[Get('/exports/latest', middleware: 'auth')]
    #[RateLimit(2, per: 'day', bucket: 'exports')]
    public function latest(): void
    {
    }
}

class RateLimitTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-rate-limit-test');
        config(['auth' => ['tokens' => 'jwt', 'jwt' => ['secret' => 'rate-limit-test']]]);
        $app->make(Router::class)->registerController(LimitedController::class);

        return $app;
    }

    public function test_a_caller_past_the_limit_gets_a_429_with_retry_after(): void
    {
        $this->post('/login')->assertNoContent()->assertHeader('RateLimit-Limit', '3')->assertHeader('RateLimit-Remaining', '2');
        $this->post('/login')->assertHeader('RateLimit-Remaining', '1');
        $this->post('/login')->assertHeader('RateLimit-Remaining', '0');

        $limited = $this->post('/login')->assertStatus(429)->assertHeader('RateLimit-Remaining', '0');
        $retryAfter = (int) $limited->response->headers->get('Retry-After');

        $this->assertGreaterThan(0, $retryAfter);
        $this->assertLessThanOrEqual(86400, $retryAfter);
        $this->assertSame((string) $retryAfter, $limited->response->headers->get('RateLimit-Reset'));
        $limited->assertJson(['title' => 'Too Many Requests', 'status' => 429, 'detail' => "Too many requests. Try again in $retryAfter seconds."]);
    }

    public function test_each_user_has_their_own_count_and_routes_can_share_a_bucket(): void
    {
        $this->actingAs(1)->get('/exports')->assertNoContent();
        $this->actingAs(1)->get('/exports/latest')->assertNoContent();
        $this->actingAs(1)->get('/exports')->assertStatus(429);
        $this->actingAs(1)->get('/exports/latest')->assertStatus(429);

        $this->actingAs(2)->get('/exports')->assertNoContent()->assertHeader('RateLimit-Remaining', '1');
    }

    public function test_openapi_documents_the_429(): void
    {
        $responses = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true)['paths']['/login']['post']['responses'];

        $this->assertSame('#/components/schemas/Problem', $responses['429']['content']['application/problem+json']['schema']['$ref']);
    }

    public function test_a_limit_needs_a_known_unit(): void
    {
        $this->expectExceptionMessage('Rate limit per [fortnight] must be seconds or one of: second, minute, hour, day.');
        new RateLimit(5, per: 'fortnight');
    }
}
