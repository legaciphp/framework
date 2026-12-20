<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Routing\Attributes\Get;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Relations\AuthorFactory;
use Tests\Fixtures\Relations\CommentFactory;
use Tests\Fixtures\Relations\Note;
use Tests\Fixtures\Relations\NoteFactory;
use Tests\Fixtures\Relations\NoteTagFactory;

final class RelatedNoteController
{
    #[Get('/notes/{id}', name: 'notes.show', errors: [404])]
    public function show(int $id, Connection $db): Note
    {
        return $db->table('rel_notes')->where('id', $id)->with('author', 'comments.user', 'tags')->fetchOne(Note::class) ?? abort(404);
    }

    #[Get('/notes', name: 'notes.index')]
    #[\Legaci\Validation\Rules\ListOf(Note::class)]
    public function index(Connection $db): array
    {
        return $db->table('rel_notes')->orderBy('id')->fetch(Note::class);
    }
}

class FactoryTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-factory-test');
        $app->make(\Legaci\Routing\Router::class)->registerController(RelatedNoteController::class);

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table rel_users (id integer primary key, name text not null)');
        $db->execute('create table rel_notes (id integer primary key, title text not null, author_id integer, pinned integer not null default 0)');
        $db->execute('create table rel_comments (id integer primary key, note_id integer not null, user_id integer not null, body text not null)');
        $db->execute('create table rel_tags (id integer primary key, name text not null)');
        $db->execute('create table rel_note_tag (note_id integer not null, tag_id integer not null)');
        $app->instance(Connection::class, $db);

        return $app;
    }

    private function rows(string $table): int
    {
        return $this->app()->make(Connection::class)->table($table)->count();
    }

    public function test_create_returns_the_stored_row_and_numbers_each_factorys_rows(): void
    {
        $first = $this->factory(NoteFactory::class)->create();
        $second = $this->factory(NoteFactory::class)->create();

        $this->assertSame(['id', 'title', 'author_id', 'pinned'], array_keys($first));
        $this->assertSame(0, (int) $first['pinned'], 'Column defaults come back with the row.');
        $this->assertSame((int) substr($first['title'], 5) + 1, (int) substr($second['title'], 5));

        // Each note made its own author, and the author factory counts separately.
        $this->assertNotEquals($first['author_id'], $second['author_id']);
        $this->assertSame(2, $this->rows('rel_users'));
    }

    public function test_values_and_states_override_the_definition_and_skip_its_closures(): void
    {
        $author = $this->factory(AuthorFactory::class)->create(['name' => 'Ada']);
        $notes = $this->factory(NoteFactory::class);

        $mine = $notes->create(['author_id' => $author['id'], 'title' => 'Mine']);
        $this->assertSame([$author['id'], 'Mine'], [$mine['author_id'], $mine['title']]);
        $this->assertNull($notes->anonymous()->create()['author_id']);
        $this->assertSame(1, $this->rows('rel_users'), 'An overridden closure never runs, so no extra authors were made.');

        // Later states win over earlier ones, a test's values over both, and state() leaves the original alone.
        $pinned = $notes->anonymous()->state(['pinned' => 1, 'title' => 'State'])->state(fn (array $row) => ['title' => $row['title'].' twice']);
        $this->assertSame(['State twice', 1], [$pinned->make()['title'], $pinned->make()['pinned']]);
        $this->assertSame('Given', $pinned->make(['title' => 'Given'])['title']);
        $this->assertArrayNotHasKey('pinned', $notes->make(['author_id' => null]));
        $this->assertSame(1, $this->rows('rel_users'), 'make() with the author given inserts nothing.');
    }

    public function test_closures_see_the_values_before_them(): void
    {
        $note = $this->factory(NoteFactory::class)->create();
        $comment = $this->factory(CommentFactory::class)->create(['note_id' => $note['id']]);

        $this->assertSame($note['author_id'], $comment['user_id'], "The comment's user defaults to its note's author.");
        $this->assertCount(2, $this->factory(CommentFactory::class)->createMany(2, ['note_id' => $note['id']]));
        $this->assertSame(1, $this->rows('rel_notes'));
    }

    public function test_a_route_returns_rows_from_factories_with_their_relations_matching_the_contract(): void
    {
        $note = $this->factory(NoteFactory::class)->create(['title' => 'Ship it']);
        $this->factory(CommentFactory::class)->createMany(2, ['note_id' => $note['id']]);
        $link = $this->factory(NoteTagFactory::class)->create(['note_id' => $note['id']]);
        $this->assertSame(['note_id', 'tag_id'], array_keys($link), 'A factory without a key returns the values it inserted.');

        // Every response is checked against the OpenAPI document, relations included.
        $response = $this->get($this->url('notes.show', ['id' => $note['id']]))
            ->assertOk()
            ->assertJsonPath('title', 'Ship it')
            ->assertJsonPath('author.id', (int) $note['author_id'])
            ->assertJsonCount(2, 'comments')
            ->assertJsonPath('comments.0.user.id', (int) $note['author_id'])
            ->assertJsonCount(1, 'tags');

        $this->assertGreaterThan($response->json('comments.1.id'), $response->json('comments.0.id'), 'Comments come newest first.');
        $this->get($this->url('notes.show', ['id' => 999]))->assertNotFound();

        // Without with(), the list leaves relations out, which the contract allows.
        $this->assertSame([['id' => (int) $note['id'], 'title' => 'Ship it']], $this->get($this->url('notes.index'))->assertOk()->json());
    }
}
