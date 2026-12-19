<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\AuthenticationException;
use Legaci\Auth\Jwt;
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
        $this->assertSame([401, ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Unauthenticated.'], 'Bearer'], $this->send('/me'));
        $this->assertSame([401, ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Unauthenticated.'], 'Bearer'], $this->send('/me', $ada.'x'));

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

    /**
     * Sign a JWT by hand, so the tests don't trust Jwt::issue().
     */
    protected function sign(array $claims, string $alg = 'HS256', string $secret = 'twelve-dollar-challenge', array $header = []): string
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => $alg, 'typ' => 'JWT', ...$header]));
        $body = $b64(json_encode($claims));
        $hash = ['HS256' => 'sha256', 'HS512' => 'sha512'][$alg] ?? 'sha256';

        return "$head.$body.".($alg === 'none' ? '' : $b64(hash_hmac($hash, "$head.$body", $secret, true)));
    }

    protected function useJwt(): void
    {
        config(['auth.tokens' => 'jwt', 'auth.jwt' => ['secret' => 'twelve-dollar-challenge']]);
        $this->app->make(Router::class)->get('/claims', fn (Auth $auth) => ['id' => $auth->id(), 'username' => $auth->claim('username')])->middleware('auth');
    }

    public function test_jwt_mode_accepts_a_signed_token_and_exposes_its_claims(): void
    {
        $this->useJwt();
        $token = $this->sign(['sub' => '2', 'username' => 'grace', 'exp' => time() + 60]);

        $this->assertSame([200, ['id' => 2, 'username' => 'grace'], null], $this->send('/claims', $token));
        // user() loads the users row for the token's subject.
        $this->assertSame('Grace', $this->send('/me', $token)[1]['displayName']);
        // Tokens it issues verify too.
        $this->assertSame(200, $this->send('/claims', $this->app->make(Jwt::class)->issue(1, ['username' => 'ada']))[0]);
    }

    public function test_jwt_mode_rejects_forged_expired_and_malformed_tokens(): void
    {
        $this->useJwt();
        $valid = $this->sign(['sub' => '1', 'exp' => time() + 60]);
        [$head, , $signature] = explode('.', $valid);
        $tampered = $head.'.'.rtrim(strtr(base64_encode(json_encode(['sub' => '2', 'exp' => time() + 60])), '+/', '-_'), '=').'.'.$signature;

        foreach ([
            'alg none' => $this->sign(['sub' => '1', 'exp' => time() + 60], 'none'),
            'other algorithm, same secret' => $this->sign(['sub' => '1', 'exp' => time() + 60], 'HS512'),
            'wrong secret' => $this->sign(['sub' => '1', 'exp' => time() + 60], secret: 'guess'),
            'tampered payload' => $tampered,
            'expired' => $this->sign(['sub' => '1', 'exp' => time() - 1]),
            'no exp' => $this->sign(['sub' => '1']),
            'exp as a string' => $this->sign(['sub' => '1', 'exp' => (string) (time() + 60)]),
            'not yet valid' => $this->sign(['sub' => '1', 'exp' => time() + 60, 'nbf' => time() + 30]),
            'garbage' => 'abc',
        ] as $case => $token) {
            $this->assertSame([401, ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Unauthenticated.'], 'Bearer'], $this->send('/claims', $token), $case);
        }
    }

    public function test_authentication_failures_say_why(): void
    {
        $this->useJwt();
        $reason = function (?string $header): ?string {
            $request = Request::create('/claims');
            $header === null || $request->headers->set('Authorization', $header);

            try {
                $this->app->make(\Legaci\Auth\Authenticate::class)->handle($request, fn () => new \Symfony\Component\HttpFoundation\Response());
            } catch (AuthenticationException $e) {
                return $e->reason;
            }

            return null;
        };

        $this->assertSame('missing', $reason(null));
        $this->assertSame('missing', $reason('Basic abc'));
        $this->assertSame('invalid', $reason('Bearer abc'));
        $this->assertSame('claims', $reason('Bearer '.$this->sign(['exp' => time() + 60])));
        $this->assertNull($reason('Bearer '.$this->sign(['sub' => 'ada', 'exp' => time() + 60])), 'A non-numeric subject is a valid string ID.');
    }
}
