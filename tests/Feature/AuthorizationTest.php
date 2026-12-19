<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\Can;
use Legaci\Auth\Gate;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Delete;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;

final class Member
{
    public function __construct(public int $id, public bool $owner)
    {
    }
}

final class MemberAbilities
{
    public function delete(Member $user, int $id): bool
    {
        return $user->owner && $user->id !== $id;
    }
}

final class MemberController
{
    #[Delete('/members/{id}', middleware: 'auth')]
    #[Can('members.delete')]
    public function destroy(int $id): void
    {
    }

    #[Post('/members/{id}/transfer', middleware: 'auth')]
    #[Can('members.delete')]
    #[Can('billing.manage')]
    public function transfer(int $id): void
    {
    }
}

class AuthorizationTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-authorization-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'auth' => ['user' => Member::class],
        ]);

        $db = $app->make(Connection::class);
        $db->execute('create table users (id integer primary key, owner integer not null)');
        $db->execute('create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text)');
        $db->insert('users', ['id' => 1, 'owner' => 1]);
        $db->insert('users', ['id' => 2, 'owner' => 0]);

        $gate = $app->make(Gate::class);
        $gate->define('members.delete', [MemberAbilities::class, 'delete']);
        $gate->define('billing.manage', fn (Member $user) => false);

        $router = $app->make(Router::class);
        $router->registerController(MemberController::class);
        $router->get('/reports', fn () => 'ok')->middleware('can:members.delete');

        return $app;
    }

    public function test_a_route_checks_its_ability_with_the_signed_in_user_and_route_parameters(): void
    {
        $this->delete('/members/2')->assertUnauthorized();
        $this->actingAs(2)->delete('/members/1')->assertForbidden()->assertJson(['title' => 'Forbidden', 'status' => 403, 'detail' => 'This action is not allowed.']);

        // The owner may delete others but not themself: the check sees {id}.
        $this->actingAs(1)->delete('/members/1')->assertForbidden();
        $this->actingAs(1)->delete('/members/2')->assertNoContent();
    }

    public function test_every_ability_on_a_route_must_allow_and_guests_have_none(): void
    {
        $this->actingAs(1)->post('/members/2/transfer')->assertForbidden();

        // "can:" without "auth": nobody is signed in, so the answer is 401.
        $this->get('/reports')->assertUnauthorized();
        $this->assertFalse($this->app()->make(Gate::class)->allows('members.delete', ['id' => 2]));
    }

    public function test_openapi_lists_the_abilities_a_route_needs(): void
    {
        $responses = $this->app()->make(Generator::class)->generate()['paths']['/members/{id}/transfer']['post']['responses'];

        $this->assertSame('The user lacks one of these abilities: members.delete, billing.manage.', $responses['403']['description']);
        $this->assertArrayHasKey('401', $responses);
        $this->assertSame('The user lacks the members.delete ability.', $this->app()->make(Generator::class)->generate()['paths']['/reports']['get']['responses']['403']['description']);
    }

    public function test_acting_as_a_user_with_jwts_carries_their_claims(): void
    {
        $this->app()->make('config')->set(['auth.tokens' => 'jwt', 'auth.jwt' => ['secret' => 'test-secret']]);
        $this->app()->make(Router::class)->get('/claims', fn (Auth $auth) => ['id' => $auth->id(), 'role' => $auth->claim('role')])->middleware('auth');

        $this->actingAs(2, ['role' => 'auditor'])->get('/claims')->assertOk()->assertJson(['id' => 2, 'role' => 'auditor']);
    }
}
