<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\Jwt;
use Legaci\Auth\Scope;
use Legaci\Auth\Tokens;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScopedNoteController
{
    #[Get('/scoped/notes', name: 'scoped.index', middleware: 'auth')]
    #[Scope('notes:read')]
    public function index(Auth $auth): array
    {
        return ['scopes' => $auth->scopes()];
    }

    #[Post('/scoped/notes/{id}/publish', name: 'scoped.publish', middleware: 'auth')]
    #[Scope('notes:read', 'notes:write')]
    #[Scope('publish')]
    public function publish(int $id): null
    {
        return null;
    }
}

class ScopesTest extends TestCase
{
    use MakesRequests;

    private string $kind = 'database';

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-scopes-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'auth' => ['tokens' => $this->kind, 'jwt' => ['secret' => str_repeat('s', 32)]],
        ]);

        $app->make(Connection::class)->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text, scopes text)');
        $app->make(Router::class)->registerController(ScopedNoteController::class);

        return $app;
    }

    public static function kinds(): array
    {
        return ['database tokens' => ['database'], 'JWTs' => ['jwt']];
    }

    #[DataProvider('kinds')]
    public function test_a_route_needs_every_scope_it_names_and_unscoped_tokens_have_them_all(string $kind): void
    {
        $this->kind = $kind;

        $this->get('/scoped/notes')->assertUnauthorized();
        $this->actingAs(1)->get('/scoped/notes')->assertOk()->assertJson(['scopes' => ['*']]);

        $this->actingAs(1, scopes: ['notes:read'])->get('/scoped/notes')->assertOk()->assertJson(['scopes' => ['notes:read']]);

        // Both #[Scope]s, and every scope each lists, are required, not any one.
        $this->actingAs(1, scopes: ['notes:read', 'publish'])->post('/scoped/notes/7/publish')
            ->assertForbidden()
            ->assertJsonPath('detail', 'The token lacks the notes:write scope.')
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="notes:write"');
        $this->actingAs(1, scopes: ['notes:read', 'notes:write', 'publish'])->post('/scoped/notes/7/publish')->assertNoContent();

        // A scope's name must match exactly; a prefix grants nothing.
        $this->actingAs(1, scopes: ['notes'])->get('/scoped/notes')->assertForbidden();
    }

    public function test_a_token_from_before_scopes_grants_every_scope(): void
    {
        $this->app();
        $db = $this->app()->make(Connection::class);
        $db->execute('drop table api_tokens');
        $db->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text)');

        $token = $this->app()->make(Tokens::class)->issue(1);

        $this->withToken($token)->post('/scoped/notes/7/publish')->assertNoContent();
    }

    public function test_a_jwt_scope_claim_that_isnt_a_string_is_refused(): void
    {
        $this->kind = 'jwt';
        $jwt = $this->app()->make(Jwt::class);

        $this->withToken($jwt->issue(1, ['scope' => ['notes:read']]))->get('/scoped/notes')->assertUnauthorized();
        $this->withToken($jwt->issue(1, ['scope' => 'notes:read  publish ']))->get('/scoped/notes')->assertOk()->assertJson(['scopes' => ['notes:read', 'publish']]);
    }

    public function test_token_create_issues_scoped_tokens(): void
    {
        $console = $this->app()->make(ConsoleKernel::class);
        $this->assertSame(0, $console->call('token:create', ['user' => '1', '--scopes' => 'notes:read, publish']));

        $this->withToken(trim($console->output()))->get('/scoped/notes')->assertOk()->assertJson(['scopes' => ['notes:read', 'publish']]);
        $this->assertSame('notes:read publish', $this->app()->make(Connection::class)->table('api_tokens')->value('scopes'));
    }

    public function test_openapi_lists_the_scopes_on_the_security_requirement(): void
    {
        $operation = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true)['paths']['/scoped/notes/{id}/publish']['post'];

        $this->assertSame([['bearerAuth' => ['notes:read', 'notes:write', 'publish']]], $operation['security']);
        $this->assertSame('The token lacks one of these scopes: notes:read, notes:write, publish.', $operation['responses']['403']['description']);
    }
}
