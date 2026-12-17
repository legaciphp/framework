<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\Tokens;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;

final class AuthUser
{
    public function __construct(public int $id, public string $displayName)
    {
    }
}

class AuthTest extends TestCase
{
    protected Application $app;

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir().'/legaci-auth-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'auth' => ['user' => AuthUser::class],
        ]);

        $db = $this->app->make(Connection::class);
        $db->execute('create table users (id integer primary key, display_name text not null)');
        $db->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text)');
        $db->insert('users', ['id' => 1, 'display_name' => 'Ada']);
        $db->insert('users', ['id' => 2, 'display_name' => 'Grace']);

        $router = $this->app->make(Router::class);
        $router->get('/me', fn (Auth $auth) => $auth->user())->middleware('auth');
        $router->get('/whoami', fn (Auth $auth) => ['id' => $auth->id()]);
    }

    protected function send(string $uri, ?string $token = null): array
    {
        $request = Request::create($uri);

        if ($token !== null) {
            $request->headers->set('Authorization', "Bearer $token");
        }

        $response = $this->app->make(Kernel::class)->handle($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true), $response->headers->get('WWW-Authenticate')];
    }

    public function test_a_valid_bearer_token_logs_in_its_user_and_others_get_401(): void
    {
        $tokens = $this->app->make(Tokens::class);
        $ada = $tokens->issue(1);

        $this->assertStringStartsWith('lgc_', $ada);
        $this->assertSame([200, ['id' => 1, 'displayName' => 'Ada'], null], $this->send('/me', $ada));
        $this->assertSame([401, ['message' => 'Unauthenticated.'], 'Bearer'], $this->send('/me'));
        $this->assertSame([401, ['message' => 'Unauthenticated.'], 'Bearer'], $this->send('/me', $ada.'x'));

        // Only the hash is stored, and a revoked token stops working.
        $this->assertSame(0, $this->app->make(Connection::class)->scalar('select count(*) from api_tokens where hash = ?', [$ada]));
        $this->assertTrue($tokens->revoke($ada));
        $this->assertSame(401, $this->send('/me', $ada)[0]);
    }

    public function test_a_worker_never_carries_one_requests_user_into_the_next(): void
    {
        $tokens = $this->app->make(Tokens::class);

        $this->assertSame('Ada', $this->send('/me', $tokens->issue(1))[1]['displayName']);
        $this->assertSame(['id' => null], $this->send('/whoami')[1]);
        $this->assertSame('Grace', $this->send('/me', $tokens->issue(2))[1]['displayName']);
    }

    public function test_openapi_marks_routes_behind_auth_as_needing_a_bearer_token(): void
    {
        $document = $this->app->make(Generator::class)->generate();

        $this->assertSame([['bearerAuth' => []]], $document['paths']['/me']['get']['security']);
        $this->assertArrayHasKey('401', $document['paths']['/me']['get']['responses']);
        $this->assertArrayNotHasKey('security', $document['paths']['/whoami']['get']);
        $this->assertSame(['type' => 'http', 'scheme' => 'bearer'], $document['components']['securitySchemes']['bearerAuth']);
    }
}
