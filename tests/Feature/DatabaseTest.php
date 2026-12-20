<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Database\Attributes\BelongsTo;
use Legaci\Database\Attributes\HasMany;
use Legaci\Database\Connection;
use Legaci\Database\Migrator;
use Legaci\Pagination\PageMeta;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\Relations\Comment;
use Tests\Fixtures\Relations\Note;

enum NoteStatus: int
{
    case Draft = 1;
    case Published = 2;
}

final class NoteRow
{
    public function __construct(
        public int $id,
        public string $noteTitle,
        public bool $isPinned,
        public NoteStatus $status,
        public DateTimeImmutable $createdAt,
        public array $tags,
        public ?string $summary,
        public string $source = 'api',
    ) {
    }
}

final class Team
{
    public function __construct(public int $id, #[HasMany(Player::class, 'players', foreignKey: 'team_id')] public array $players = [])
    {
    }
}

final readonly class Player
{
    public function __construct(public int $id, #[BelongsTo('teams')] public Team $team)
    {
    }
}

final class Captain
{
    public string $label;

    public function __construct(public int $id, string $name, #[BelongsTo('teams')] public ?Team $team = null)
    {
        $this->label = "Captain $name";
    }
}

class DatabaseTest extends TestCase
{
    protected Connection $db;

    protected function setUp(): void
    {
        $this->db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->execute('create table notes (id integer primary key autoincrement, note_title text not null, is_pinned integer not null, status text not null, created_at text not null, tags text not null)');
    }

    public function test_rows_map_into_constructor_parameters_by_snake_case_column_with_types_converted(): void
    {
        // Status stored as text "2": an int-backed enum must still resolve.
        $id = $this->db->insert('notes', ['note_title' => 'Ship it', 'is_pinned' => 0, 'status' => '2', 'created_at' => '2026-12-17 09:30:00', 'tags' => '["a","b"]']);

        $note = $this->db->fetchOne(NoteRow::class, 'select * from notes where id = :id', ['id' => (int) $id]);

        $this->assertSame((int) $id, $note->id);
        $this->assertSame('Ship it', $note->noteTitle);
        $this->assertFalse($note->isPinned);
        $this->assertSame(NoteStatus::Published, $note->status);
        $this->assertSame('2026-12-17 09:30:00', $note->createdAt->format('Y-m-d H:i:s'));
        $this->assertSame(['a', 'b'], $note->tags);
        $this->assertNull($note->summary, 'A nullable parameter with no column is null.');
        $this->assertSame('api', $note->source, 'A parameter with a default and no column keeps its default.');
        $this->assertNull($this->db->fetchOne(NoteRow::class, 'select * from notes where id = ?', [999]));
    }

    public function test_a_page_counts_every_matching_row_and_holds_only_its_slice(): void
    {
        // Seven notes, five pinned: the page counts only rows the query matches.
        foreach (range(1, 7) as $n) {
            $this->db->insert('notes', ['note_title' => "Note $n", 'is_pinned' => (int) ($n <= 5), 'status' => '1', 'created_at' => '2026-12-17', 'tags' => '[]']);
        }

        $sql = 'select * from notes where is_pinned = :pinned order by id desc';
        $page = $this->db->fetchPage(NoteRow::class, $sql, ['pinned' => 1], 2, 2);

        $this->assertSame(['Note 3', 'Note 2'], array_map(fn (NoteRow $note) => $note->noteTitle, $page->data));
        $this->assertEquals(new PageMeta(currentPage: 2, lastPage: 3, perPage: 2, total: 5, from: 3, to: 4), $page->meta);

        $last = $this->db->selectPage($sql, ['pinned' => 1], 3, 2);
        $this->assertSame(['Note 1'], array_column($last->data, 'note_title'));
        $this->assertSame([5, 5], [$last->meta->from, $last->meta->to]);

        $beyond = $this->db->selectPage($sql, ['pinned' => 1], 4, 2);
        $this->assertEquals(new PageMeta(currentPage: 4, lastPage: 3, perPage: 2, total: 5, from: null, to: null), $beyond->meta);
        $this->assertSame([], $beyond->data);

        $none = $this->db->selectPage('select * from notes where id > ?', [100], 1, 2);
        $this->assertEquals(new PageMeta(currentPage: 1, lastPage: 1, perPage: 2, total: 0, from: null, to: null), $none->meta);
    }

    public function test_a_failure_in_a_nested_transaction_rolls_back_the_outer_one(): void
    {
        try {
            $this->db->transaction(function (Connection $db) {
                $db->insert('notes', ['note_title' => 'outer', 'is_pinned' => 0, 'status' => '1', 'created_at' => '2026-12-17', 'tags' => '[]']);
                $db->transaction(fn () => throw new RuntimeException('inner failed'));
            });
            $this->fail('The exception should propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('inner failed', $e->getMessage());
        }

        $this->assertSame(0, $this->db->scalar('select count(*) from notes'));

        $this->db->transaction(fn (Connection $db) => $db->insert('notes', ['note_title' => 'after', 'is_pinned' => 1, 'status' => '1', 'created_at' => '2026-12-17', 'tags' => '[]']));
        $this->assertSame(1, $this->db->scalar('select count(*) from notes'));
    }

    public function test_reset_rolls_back_a_transaction_a_request_left_open(): void
    {
        $this->db->pdo()->beginTransaction();
        $this->db->insert('notes', ['note_title' => 'abandoned', 'is_pinned' => 0, 'status' => '1', 'created_at' => '2026-12-17', 'tags' => '[]']);

        $this->db->reset();

        $this->assertFalse($this->db->pdo()->inTransaction());
        $this->assertSame(0, $this->db->scalar('select count(*) from notes'));
    }

    public function test_migrations_from_every_folder_run_in_name_order_once_and_create_a_missing_sqlite_file(): void
    {
        $dir = sys_get_temp_dir().'/legaci-migrations-'.bin2hex(random_bytes(4));
        mkdir("$dir/app", 0777, true);
        mkdir("$dir/module");
        // The app's folder comes first, but its migration depends on the
        // module's: files sort by name across folders, not folder by folder.
        file_put_contents("$dir/app/2026_12_17_000002_add_tag.sql", "insert into tags (name) values ('first');");
        file_put_contents("$dir/module/2026_12_17_000001_create_tags.sql", 'create table tags (name text not null);');
        $db = new Connection(['driver' => 'sqlite', 'database' => "$dir/database.sqlite"]);
        $folders = ["$dir/app", "$dir/module"];

        $this->assertSame(['2026_12_17_000001_create_tags', '2026_12_17_000002_add_tag'], (new Migrator($db, $folders))->run());
        $this->assertSame([], (new Migrator($db, $folders))->run());
        $this->assertSame(1, $db->scalar('select count(*) from tags'));
    }

    public function test_the_query_builder_filters_sorts_pages_and_writes_with_bound_values_and_quoted_names(): void
    {
        $this->db->execute('create table tasks (id integer primary key, title text not null, priority integer not null, owner text)');
        foreach ([[1, 'Write', 3, 'ada'], [2, 'Test', 1, null], [3, 'Ship', 3, 'grace'], [4, 'Fix', 2, 'ada'], [5, 'Plan', 3, null]] as [$id, $title, $priority, $owner]) {
            $this->db->table('tasks')->insert(['id' => $id, 'title' => $title, 'priority' => $priority, 'owner' => $owner]);
        }
        $ids = fn ($query) => array_column($query->get(), 'id');
        $tasks = fn () => $this->db->table('tasks');

        $this->assertSame([3, 1], $ids($tasks()->where('priority', 3)->where('owner', '!=', null)->orderBy('title')));
        $this->assertSame([5, 2], $ids($tasks()->where('owner', null)->orderBy('id', 'DESC')));
        $this->assertSame([4, 2], $ids($tasks()->where('priority', '<', 3)->orderBy('priority', 'desc')));
        $this->assertSame([1, 4], $ids($tasks()->where('owner', ['ada', 'nobody'])));
        $this->assertSame([3], $ids($tasks()->where('owner', '!=', ['ada'])), 'not in skips nulls, as SQL does.');
        $this->assertSame([], $ids($tasks()->where('owner', [])));
        $this->assertSame([2, 4], $ids($tasks()->whereRaw('lower(title) like ? or priority < ?', ['%t%', 3])->where('id', '!=', 1)->orderBy('id')->offset(0)), 'A raw condition is wrapped, so its "or" stays inside.');
        $this->assertSame([3, 5, 4], $ids($tasks()->orderBy('priority', 'desc')->orderBy('id')->offset(1)->limit(3)));
        $this->assertSame([4, 2], $ids($tasks()->orderBy('priority', 'desc')->offset(3)));
        $this->assertSame([['title' => 'Ship']], $tasks()->select('title')->where('id', 3)->get());

        $page = $tasks()->where('priority', 3)->orderBy('id', 'desc')->page(2, 2);
        $this->assertSame([1], array_column($page->data, 'id'));
        $this->assertSame([3, 2], [$page->meta->total, $page->meta->lastPage]);
        $this->assertSame('Fix', $tasks()->where('owner', 'ada')->orderBy('id', 'desc')->value('title'));
        $this->assertNull($tasks()->where('id', 99)->value('title'));
        $this->assertSame([2, true, false], [$tasks()->where('owner', 'ada')->count(), $tasks()->where('id', 5)->exists(), $tasks()->where('id', 6)->exists()]);

        $this->assertSame(2, $tasks()->where('owner', 'ada')->update(['owner' => 'grace', 'priority' => 0]));
        $this->assertSame([1, 3, 4], $ids($tasks()->where('owner', 'grace')->orderBy('id')));
        $this->assertSame(2, $tasks()->where('priority', 0)->delete());
        $this->assertSame([2, 3, 5], $ids($tasks()->orderBy('id')));

        // Names are quoted, so a sort column from a request can't run SQL; operators come from a fixed list.
        try {
            $tasks()->orderBy('title"; drop table tasks; --')->get();
            $this->fail('Ordered by a column that is not a name.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('[title"; drop table tasks; --] isn\'t a column name.', $e->getMessage());
        }
        $this->assertSame(3, $tasks()->count());
        $this->assertSame([3, 2], $ids($tasks()->where('tasks.id', '<', 5)->orderBy('tasks.title')), 'table.column works.');
        $this->assertSame('`a``b`.`c`', (new Connection(['driver' => 'mysql']))->quote('a`b.c'));
        $this->expectExceptionMessage('Unknown operator [or 1=1 or]');
        $tasks()->where('id', 'or 1=1 or', 1);
    }

    public function test_rollback_undoes_the_last_run_newest_first_and_refuses_files_without_a_down_section(): void
    {
        $dir = sys_get_temp_dir().'/legaci-rollback-'.bin2hex(random_bytes(4));
        mkdir($dir);
        touch("$dir/database.sqlite");
        $db = new Connection(['driver' => 'sqlite', 'database' => "$dir/database.sqlite"]);
        // A table from before batches, which run() upgrades.
        $db->pdo()->exec("create table migrations (name varchar(255) primary key, ran_at varchar(32) not null); insert into migrations values ('2026_12_01_000000_old', '2026-12-01')");
        $migrator = new Migrator($db, [$dir]);

        // Dropping tags before deleting its rows would fail: one run undoes newest first.
        file_put_contents("$dir/2026_12_17_000001_create_tags.sql", "create table tags (name text not null);\n-- down\ndrop table tags;");
        file_put_contents("$dir/2026_12_17_000002_add_tag.sql", "insert into tags (name) values ('first');\n\n-- DOWN\ndelete from tags where name = 'first'; insert into log values ('undone');");
        $db->pdo()->exec('create table log (entry text)');
        $migrator->run();
        file_put_contents("$dir/2026_12_17_000003_add_color.sql", "alter table tags add column color text;\n-- down\nalter table tags drop column color;");
        $migrator->run();

        $this->assertSame(['2026_12_17_000003_add_color'], $migrator->rollback());
        $this->assertSame(['name'], array_keys($db->selectOne("select * from tags")));
        $this->assertSame(['2026_12_17_000002_add_tag', '2026_12_17_000001_create_tags'], $migrator->rollback());
        $this->assertSame(['undone'], array_column($db->select('select entry from log'), 'entry'));
        $this->assertNull($db->scalar("select name from sqlite_master where name = 'tags'"));
        $this->assertSame(['2026_12_01_000000_old'], array_column($db->select('select name from migrations'), 'name'));

        // Two runs undone at once; then a file without "-- down" stops the rollback before it starts.
        $migrator->run();
        file_put_contents("$dir/2026_12_17_000000_forever.sql", 'create table forever (id integer);');
        $migrator->run();
        try {
            $migrator->rollback(2);
            $this->fail('Rolled back a migration without a down section.');
        } catch (\LogicException $e) {
            $this->assertSame('Migration [2026_12_17_000000_forever] has no "-- down" section, so it can\'t be rolled back.', $e->getMessage());
        }
        $this->assertSame(5, $db->scalar('select count(*) from migrations'));

        unlink("$dir/2026_12_17_000000_forever.sql");
        $db->execute("delete from migrations where name = '2026_12_17_000000_forever'");
        $this->assertSame(['2026_12_17_000003_add_color', '2026_12_17_000002_add_tag', '2026_12_17_000001_create_tags'], $migrator->rollback());
    }

    public function test_relations_that_lead_back_load_as_deep_as_named(): void
    {
        $this->db->execute('create table teams (id integer primary key)');
        $this->db->execute('create table players (id integer primary key, team_id integer not null)');
        $this->db->insert('teams', ['id' => 1]);
        $this->db->insert('players', ['id' => 7, 'team_id' => 1]);

        $team = $this->db->table('teams')->with('players.team.players')->fetchOne(Team::class);

        // Player is readonly, which building without its constructor must still fill.
        $this->assertSame(7, $team->players[0]->team->players[0]->id);
        $this->assertFalse(isset($team->players[0]->team->players[0]->team));
    }

    public function test_relations_refuse_unknown_names_missing_key_columns_and_missing_required_rows(): void
    {
        $this->db->execute('create table rel_users (id integer primary key, name text not null)');
        $this->db->execute('create table rel_notes (id integer primary key, title text not null, author_id integer)');
        $this->db->execute('create table rel_comments (id integer primary key, note_id integer not null, user_id integer not null, body text not null)');
        $this->db->insert('rel_notes', ['title' => 'One', 'author_id' => 7]);
        $this->db->insert('rel_comments', ['note_id' => 1, 'user_id' => 7, 'body' => 'Orphan']);

        $failure = function (callable $load): string {
            try {
                $load();
            } catch (LogicException $e) {
                return $e->getMessage();
            }

            $this->fail('Expected a LogicException.');
        };

        try {
            $this->db->table('rel_notes')->with('author', 'autor')->fetch(Note::class);
            $this->fail('Expected an unknown relation to be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('[Tests\Fixtures\Relations\Note] has no relation [autor]; it has author, comments, tags.', $e->getMessage());
        }
        $this->assertSame(
            'Select the [author_id] column to load [Tests\Fixtures\Relations\Note::$author].',
            $failure(fn () => $this->db->table('rel_notes')->select('id', 'title')->with('author')->fetch(Note::class)),
        );
        $this->assertSame(
            'Cannot build [Tests\Feature\Captain] without some relations: its constructor parameter [$name] must be a promoted property, since the constructor doesn\'t run.',
            $failure(fn () => $this->db->mapRow(Captain::class, ['id' => 1, 'name' => 'Ada'])),
        );
        $this->assertSame('Captain Ada', $this->db->mapRow(Captain::class, ['id' => 1, 'name' => 'Ada', 'team_id' => null], ['team'])->label, 'With every relation loaded, the constructor runs.');
        $this->assertStringContainsString(
            'no row was found for its relation [$user]',
            $failure(fn () => $this->db->table('rel_comments')->with('user')->fetch(Comment::class)),
            'A required relation whose row is gone fails loudly rather than building half an object.',
        );
    }
}
