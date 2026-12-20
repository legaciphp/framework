<?php

namespace Tests\Feature;

use Legaci\Auth\Jwt;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\OpenApi\Generator;
use Legaci\Queue\Queue;
use Legaci\Queue\Worker;
use Legaci\Routing\Attributes\Delete;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Tenancy\Tenancy;
use Legaci\Tenancy\Tenant;
use Legaci\Testing\MakesRequests;
use LogicException;
use PHPUnit\Framework\TestCase;

final class TenantNoteController
{
    #[Get('/tenant/notes', name: 'tenant.notes', middleware: 'tenant')]
    public function index(Connection $db, Tenant $tenant): array
    {
        return ['tenant' => $tenant->key, 'titles' => array_column($db->table('notes')->orderBy('id')->get(), 'title')];
    }

    #[Post('/tenant/notes', name: 'tenant.notes.store', middleware: 'tenant')]
    public function store(Connection $db, Queue $queue): array
    {
        $id = (int) $db->table('notes')->insert(['title' => 'Made here']);
        $queue->push(new CopyNote($id));

        return ['id' => $id];
    }

    #[Delete('/tenant/notes/{id}', name: 'tenant.notes.destroy', middleware: 'tenant', errors: [404])]
    public function destroy(int $id, Connection $db): null
    {
        return $db->table('notes')->where('id', $id)->delete() === 1 ? null : abort(404);
    }

    #[Get('/members/notes', name: 'members.notes', middleware: ['tenant', 'auth'])]
    public function tenantFirst(Connection $db): array
    {
        return ['count' => $db->table('notes')->count()];
    }

    #[Get('/members/latest', name: 'members.latest', middleware: ['auth', 'tenant'])]
    public function authFirst(Connection $db): array
    {
        return ['count' => $db->table('notes')->count()];
    }
}

/** A queued job that copies a note through the query builder, so it needs the tenant it was queued for. */
final class CopyNote
{
    public function __construct(public int $id)
    {
    }

    public function handle(Connection $db): void
    {
        $title = $db->table('notes')->where('id', $this->id)->value('title');
        $db->table('notes')->insert(['title' => "$title (copy)"]);
    }
}

class TenancyTest extends TestCase
{
    use MakesRequests;

    /** @var array<string, mixed> */
    private array $tenancy = ['identify' => 'header', 'tables' => ['notes']];

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-tenancy-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue' => ['connection' => 'database'],
            'tenancy' => $this->tenancy + ['domain' => 'example.com'],
            'auth' => ['jwt' => ['secret' => str_repeat('s', 32)]],
        ]);

        $app->make(Connection::class)->pdo()->exec("
            create table tenants (id integer primary key, slug text not null unique);
            create table users (id integer primary key, tenant_id integer not null);
            create table notes (id integer primary key, tenant_id integer not null, title text not null);
            create table api_tokens (id integer primary key autoincrement, user_id integer not null, name text not null, hash text not null unique, created_at text not null, last_used_at text, scopes text);
            create table jobs (id integer primary key autoincrement, queue text not null, payload text not null, attempts integer not null default 0, reserved_at integer, available_at integer not null, created_at integer not null);
            create table failed_jobs (id integer primary key autoincrement, queue text not null, payload text not null, exception text not null, failed_at text not null);
            insert into tenants values (1, 'acme'), (2, 'globex');
            insert into users values (10, 1), (20, 2);
            insert into notes values (1, 1, 'Acme plan'), (2, 2, 'Globex plan'), (3, 1, 'Acme budget');
        ");
        $app->make(Router::class)->registerController(TenantNoteController::class);

        return $app;
    }

    private function db(): Connection
    {
        return $this->app()->make(Connection::class);
    }

    public function test_each_tenant_reads_and_deletes_only_its_own_rows(): void
    {
        $this->onTenant('acme')->get('/tenant/notes')->assertOk()->assertJson(['tenant' => 'acme', 'titles' => ['Acme plan', 'Acme budget']]);
        $this->onTenant('globex')->get('/tenant/notes')->assertOk()->assertJson(['tenant' => 'globex', 'titles' => ['Globex plan']]);

        // Globex can't delete Acme's note by its ID.
        $this->delete('/tenant/notes/1')->assertNotFound();
        $this->onTenant('acme')->delete('/tenant/notes/1')->assertNoContent();
        $this->assertSame([2, 3], array_map('intval', array_column($this->db()->select('select id from notes order by id'), 'id')));
    }

    public function test_a_request_must_name_a_tenant_that_exists(): void
    {
        $this->get('/tenant/notes')->assertStatus(400)->assertJsonPath('detail', 'Name the tenant in the X-Tenant header.');
        $this->onTenant('initech')->get('/tenant/notes')->assertNotFound()->assertJsonPath('detail', 'Tenant not found.');
    }

    public function test_a_signed_in_user_must_belong_to_the_tenant_whichever_middleware_runs_first(): void
    {
        foreach (['/members/notes', '/members/latest'] as $path) {
            $this->onTenant('acme')->actingAs(10)->get($path)->assertOk()->assertJson(['count' => 2]);
            $this->onTenant('globex')->actingAs(10)->get($path)
                ->assertForbidden()
                ->assertJsonPath('detail', 'You are not a member of this tenant.');
        }
    }

    public function test_inserts_get_the_tenant_and_a_queued_job_runs_for_it(): void
    {
        $id = $this->onTenant('globex')->post('/tenant/notes')->assertOk()->json('id');
        $this->assertSame('2', (string) $this->db()->scalar('select tenant_id from notes where id = ?', [$id]));

        $this->assertNull($this->app()->make(Tenancy::class)->current(), 'The worker forgot the tenant after the request.');
        $this->app()->make(Worker::class)->work(['default'], fn () => null, stopWhenEmpty: true);

        $copy = $this->db()->selectOne("select tenant_id, title from notes where title = 'Made here (copy)'");
        $this->assertSame(['2', 'Made here (copy)'], [(string) $copy['tenant_id'], $copy['title']], 'The job read and wrote as Globex.');
        $this->assertNull($this->app()->make(Tenancy::class)->current(), 'The worker forgot the tenant after the job.');

        // A job whose tenant is gone fails instead of running for no one.
        $this->onTenant('acme')->post('/tenant/notes')->assertOk();
        $this->db()->table('tenants')->where('slug', 'acme')->delete();
        $this->app()->make(Worker::class)->work(['default'], fn () => null, stopWhenEmpty: true);
        $this->assertStringContainsString('was queued for tenant 1, which no longer exists.', (string) $this->db()->scalar('select exception from failed_jobs'));
    }

    public function test_the_query_builder_refuses_a_tenants_table_with_no_tenant_and_crossing_tenants(): void
    {
        $tenancy = $this->app()->make(Tenancy::class);
        $this->app()->bootstrap();

        try {
            $this->db()->table('notes')->count();
            $this->fail('A query on a tenant table with no tenant should throw.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('[notes] belongs to tenants, but no tenant is set.', $e->getMessage());
        }
        $this->assertSame(3, $this->db()->table('notes')->withoutTenant()->count());
        $this->assertSame(0, $this->db()->table('tenants')->where('slug', 'nobody')->count(), 'Shared tables need no tenant.');

        $acme = $tenancy->find('acme');
        $tenancy->run($acme, function () {
            $notes = fn () => $this->db()->table('notes');

            // Each scoped query binds the tenant first, then its own values, in that order.
            $this->assertSame(1, $notes()->where('title', 'like', 'Acme%')->where('id', '>', 1)->update(['title' => 'Acme costs']));
            $this->assertSame('Globex plan', $this->db()->scalar('select title from notes where id = 2'), 'Globex was untouched.');
            $this->assertTrue($notes()->where('id', 3)->exists());
            $this->assertFalse($notes()->where('id', 2)->exists());

            $page = $notes()->orderBy('id')->cursorPage(null, 1);
            $this->assertSame(['Acme plan'], array_column($page->data, 'title'));
            $this->assertSame(['Acme costs'], array_column($notes()->orderBy('id')->cursorPage($page->meta->nextCursor, 1)->data, 'title'));

            foreach ([fn () => $notes()->insert(['title' => 'Sneaky', 'tenant_id' => 2]), fn () => $notes()->where('id', 1)->update(['tenant_id' => 2])] as $cross) {
                try {
                    $cross();
                    $this->fail('Crossing tenants should throw.');
                } catch (LogicException $e) {
                    $this->assertStringContainsString('withoutTenant()', $e->getMessage());
                }
            }
        });
        $this->assertNull($tenancy->current(), 'run() restores no tenant afterwards.');
    }

    public function test_a_subdomain_names_the_tenant(): void
    {
        $this->tenancy = ['identify' => 'subdomain', 'tables' => ['notes']];

        $this->onTenant('globex')->get('/tenant/notes')->assertOk()->assertJson(['titles' => ['Globex plan']]);
        $this->withHeaders(['Host' => 'example.com'])->get('/tenant/notes')->assertStatus(400);
        $this->withHeaders(['Host' => 'eu.acme.example.com'])->get('/tenant/notes')->assertStatus(400);
        $this->withHeaders(['Host' => 'acme.example.com.evil.test'])->get('/tenant/notes')->assertStatus(400);
    }

    public function test_a_path_parameter_names_the_tenant(): void
    {
        $this->tenancy = ['identify' => 'path', 'tables' => ['notes']];
        $this->app()->make(Router::class)->get('/t/{tenant}/count', fn (Connection $db): array => ['count' => $db->table('notes')->count()])->middleware('tenant');

        $this->get('/t/acme/count')->assertOk()->assertJson(['count' => 2]);
        $this->get('/t/initech/count')->assertNotFound();
    }

    public function test_a_token_claim_names_the_tenant(): void
    {
        $this->tenancy = ['identify' => 'claim', 'tables' => ['notes']];
        $this->app()->make(Router::class)->get('/claimed', fn (Connection $db): array => ['count' => $db->table('notes')->count()])->middleware(['auth', 'tenant']);
        config(['auth.tokens' => 'jwt']);

        $this->withToken($this->app()->make(Jwt::class)->issue(10, ['tenant' => 'acme']))->get('/claimed')->assertOk()->assertJson(['count' => 2]);
        $this->withToken($this->app()->make(Jwt::class)->issue(10))->get('/claimed')->assertStatus(400)->assertJsonPath('detail', 'The token names no tenant.');
    }

    public function test_openapi_documents_the_tenant_header_and_its_errors(): void
    {
        $paths = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true)['paths'];

        $this->assertContains(['name' => 'X-Tenant', 'in' => 'header', 'required' => true, 'description' => 'The tenant the request acts for, such as "acme".', 'schema' => ['type' => 'string', 'minLength' => 1]], $paths['/tenant/notes']['get']['parameters']);
        $this->assertSame(['200', '400', '404'], array_map('strval', array_keys($paths['/tenant/notes']['get']['responses'])));
        $this->assertSame('The user is not a member of this tenant.', $paths['/members/notes']['get']['responses']['403']['description']);
    }
}
