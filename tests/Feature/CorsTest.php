<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Core\Application;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;

class CorsTest extends TestCase
{
    use MakesRequests;

    private array $cors = [];

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-cors-test');
        config(['cors' => $this->cors]);
        $router = $app->make(Router::class);
        $router->get('/notes', fn () => ['ok' => true]);
        $router->get('/me', fn (Auth $auth) => ['id' => $auth->id()])->middleware('auth');

        return $app;
    }

    private function preflight(string $origin, string $headers = 'authorization, content-type')
    {
        return $this->send('OPTIONS', '/notes', headers: ['Origin' => $origin, 'Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => $headers]);
    }

    public function test_cors_is_off_without_origins(): void
    {
        $this->get('/notes', headers: ['Origin' => 'https://app.example.com'])->assertOk();
        $this->assertFalse($this->get('/notes', headers: ['Origin' => 'https://app.example.com'])->response->headers->has('Access-Control-Allow-Origin'));
        $this->preflight('https://app.example.com')->assertStatus(405);
    }

    public function test_allowed_origins_get_preflights_and_headers_on_every_response_including_errors(): void
    {
        $this->cors = ['origins' => ['https://app.example.com', 'https://*.example.org'], 'exposed_headers' => ['Retry-After']];

        $this->preflight('https://app.example.com')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE')
            ->assertHeader('Access-Control-Allow-Headers', 'Accept, Authorization, Content-Type')
            ->assertHeader('Access-Control-Max-Age', '600');

        $this->get('/notes', headers: ['Origin' => 'https://app.example.com'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com')
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After')
            ->assertHeader('Vary', 'Origin');

        // A browser can only read a 401's body when the error carries the headers too.
        $this->get('/me', headers: ['Origin' => 'https://app.example.com'])->assertUnauthorized()->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com');

        $this->get('/notes', headers: ['Origin' => 'https://api.eu.example.org'])->assertHeader('Access-Control-Allow-Origin', 'https://api.eu.example.org');

        foreach (['https://evil.test', 'https://example.org', 'https://example.org.evil.test', 'https://evilexample.org', 'http://app.example.com'] as $origin) {
            $this->assertFalse($this->get('/notes', headers: ['Origin' => $origin])->response->headers->has('Access-Control-Allow-Origin'), $origin);
            $this->assertFalse($this->preflight($origin)->assertNoContent()->response->headers->has('Access-Control-Allow-Origin'), $origin);
        }
    }

    public function test_any_origin_gets_a_wildcard_and_may_send_any_header(): void
    {
        $this->cors = ['origins' => ['*'], 'headers' => ['*']];
        $this->get('/notes', headers: ['Origin' => 'https://a.test'])->assertHeader('Access-Control-Allow-Origin', '*');
        $this->preflight('https://a.test', 'x-trace-id')->assertHeader('Access-Control-Allow-Headers', 'x-trace-id');
    }

    public function test_credentials_never_pair_with_a_wildcard_origin(): void
    {
        $this->cors = ['origins' => ['*'], 'credentials' => true];

        $this->get('/notes', headers: ['Origin' => 'https://a.test'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://a.test')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }
}
