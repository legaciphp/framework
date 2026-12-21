<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\AuthorizationException;
use Legaci\Auth\Identity;
use Legaci\Auth\Tokens;
use Legaci\Cache\DatabaseStore;
use Legaci\Config\Repository;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Database\Migrator;
use Legaci\Queue\Queue;
use Legaci\Tenancy\Tenancy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Relations\Author;
use Tests\Fixtures\Relations\Comment;
use Tests\Fixtures\Relations\Note;
use Tests\Fixtures\Relations\Tag;

final class DriverNote
{
    public function __construct(public int $id, public string $title, public bool $pinned, public NoteStatus $status, public \DateTimeImmutable $createdAt, public array $tags)
    {
    }
}

final class DriverUser
{
    public function __construct(public int $id, public string $name)
    {
    }
}

/** Counts the selects it runs, to show relations load in batches. */
final class CountingConnection extends Connection
{
    /** @var list<string> */
    public array $selects = [];

    public function select(string $sql, array $bindings = []): array
    {
        $this->selects[] = $sql;

        return parent::select($sql, $bindings);
    }
}

/**
 * Runs the framework's own SQL on every database it supports: SQLite
 * always, and MySQL or Postgres when LEGACI_TEST_MYSQL or LEGACI_TEST_PGSQL
 * holds a URL such as mysql://legaci:secret@127.0.0.1:3306/legaci_test.
 * Each test drops and creates the tables it uses.
 */
class DatabaseDriversTest extends TestCase
{
    public static function drivers(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    /**
     * @template T of Connection
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function connect(string $driver, string $class = Connection::class): Connection
    {
        if ($driver === 'sqlite') {
            return new $class(['driver' => 'sqlite', 'database' => ':memory:']);
        }

        $url = getenv('LEGACI_TEST_'.strtoupper($driver));

        if (! $url) {
            $this->markTestSkipped('Set LEGACI_TEST_'.strtoupper($driver)." to a $driver:// URL to test it.");
        }

        $parts = parse_url($url);

        return new $class([
            'driver' => $driver,
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => $parts['port'] ?? null,
            'database' => ltrim($parts['path'] ?? '', '/'),
            'username' => urldecode($parts['user'] ?? ''),
            'password' => urldecode($parts['pass'] ?? ''),
        ] + ($driver === 'mysql' ? [] : []));
    }

    /**
     * Drop and create tables; "{id}" stands for an auto-increment key.
     */
    private function tables(Connection $db, array $tables): void
    {
        $id = match ($db->driver()) {
            'mysql' => 'bigint primary key auto_increment',
            'pgsql' => 'bigserial primary key',
            default => 'integer primary key autoincrement',
        };

        foreach (array_reverse(array_keys($tables)) as $table) {
            $db->pdo()->exec("drop table if exists $table");
        }

        foreach ($tables as $table => $columns) {
            $db->pdo()->exec("create table $table (".str_replace('{id}', $id, $columns).')');
        }
    }

    #[DataProvider('drivers')]
    public function test_rows_map_to_typed_objects_and_pages_and_transactions_work(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, ['driver_notes' => 'id {id}, title varchar(255) not null, pinned boolean not null, status varchar(10) not null, created_at varchar(32) not null, tags text not null']);

        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $db->insert('driver_notes', ['title' => "Note $n", 'pinned' => $n % 2 === 1, 'status' => (string) ($n % 2 + 1), 'created_at' => "2026-12-0$n 09:30:00", 'tags' => json_encode(["t$n"])]);
        }

        $this->assertSame(['1', '2', '3', '4', '5'], $ids, 'insert() returns each new ID.');

        $note = $db->fetchOne(DriverNote::class, 'select * from driver_notes where id = ?', [2]);
        $this->assertEquals(new DriverNote(2, 'Note 2', false, NoteStatus::Draft, new \DateTimeImmutable('2026-12-02 09:30:00'), ['t2']), $note);

        $page = $db->fetchPage(DriverNote::class, 'select * from driver_notes where pinned = ? order by id desc', [true], 2, 2);
        $this->assertSame([[1], 3, 2], [array_map(fn (DriverNote $n) => $n->id, $page->data), $page->meta->total, $page->meta->lastPage]);

        try {
            $db->transaction(function (Connection $db) {
                $db->transaction(fn (Connection $db) => $db->insert('driver_notes', ['title' => 'inner', 'pinned' => false, 'status' => '1', 'created_at' => '2026-12-09', 'tags' => '[]']));
                throw new \RuntimeException('Undo both.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(5, (int) $db->scalar('select count(*) from driver_notes'), 'An inner transaction joins the outer one and rolls back with it.');

        // The query builder: quoted names, in, null, an offset without a limit, update, delete.
        $notes = fn () => $db->table('driver_notes');
        $this->assertSame([3, 4, 5], array_map('intval', array_column($notes()->select('id')->orderBy('id')->offset(2)->get(), 'id')));
        $this->assertSame([2, 4], array_map('intval', array_column($notes()->where('pinned', false)->where('status', ['1', '2'])->orderBy('id')->get(), 'id')));
        $this->assertSame(0, $notes()->where('title', null)->count());
        $this->assertSame(2, $notes()->where('id', '>', 3)->update(['title' => 'Late']));
        $this->assertSame('Late', $notes()->where('id', 5)->value('title'));
        $this->assertSame(1, $notes()->where('id', 5)->delete());
        $this->assertTrue($notes()->where('driver_notes.id', 4)->exists());
    }

    #[DataProvider('drivers')]
    public function test_named_relations_load_for_every_row_with_one_query_each(string $driver): void
    {
        $db = $this->connect($driver, CountingConnection::class);
        $this->tables($db, [
            'rel_users' => 'id {id}, name varchar(50) not null',
            'rel_notes' => 'id {id}, title varchar(50) not null, author_id bigint null',
            'rel_comments' => 'id {id}, note_id bigint not null, user_id bigint not null, body varchar(50) not null',
            'rel_tags' => 'id {id}, name varchar(50) not null',
            'rel_note_tag' => 'note_id bigint not null, tag_id bigint not null',
        ]);

        foreach (['Ada', 'Grace', 'Linus'] as $name) {
            $db->insert('rel_users', ['name' => $name]);
        }
        // Note 3 has no author; note 2 has no comments or tags.
        foreach ([['One', 2], ['Two', 1], ['Three', null], ['Four', 2]] as [$title, $author]) {
            $db->insert('rel_notes', ['title' => $title, 'author_id' => $author]);
        }
        foreach ([[4, 3, 'c1'], [1, 1, 'c2'], [1, 1, 'c3']] as [$note, $user, $body]) {
            $db->insert('rel_comments', ['note_id' => $note, 'user_id' => $user, 'body' => $body]);
        }
        foreach (['php', 'api'] as $name) {
            $db->insert('rel_tags', ['name' => $name]);
        }
        // Linked in the reverse of id order, which the default order undoes.
        foreach ([[1, 2], [1, 1], [4, 1]] as [$note, $tag]) {
            $db->insert('rel_note_tag', ['note_id' => $note, 'tag_id' => $tag]);
        }
        $db->selects = [];

        $plain = $db->table('rel_notes')->orderBy('id')->fetch(Note::class);
        $this->assertCount(1, $db->selects, 'Without with(), no relation is loaded.');
        $this->assertSame(['id' => 1, 'title' => 'One'], get_object_vars($plain[0]), 'Unloaded relations stay unset.');
        $db->selects = [];

        $notes = $db->table('rel_notes')->with('author', 'comments.user', 'tags')->orderBy('id')->fetch(Note::class);

        $ada = new Author(1, 'Ada');
        $grace = new Author(2, 'Grace');
        $this->assertEquals([
            new Note(1, 'One', $grace, [new Comment(3, 'c3', $ada), new Comment(2, 'c2', $ada)], [new Tag(1, 'php'), new Tag(2, 'api')]),
            new Note(2, 'Two', $ada, [], []),
            new Note(3, 'Three', null, [], []),
            new Note(4, 'Four', $grace, [new Comment(1, 'c1', new Author(3, 'Linus'))], [new Tag(1, 'php')]),
        ], $notes);
        $this->assertCount(5, $db->selects, 'Notes, authors, comments, comment users, and tags: one query each for all four notes.');

        $one = $db->table('rel_notes')->where('id', 4)->with('tags')->fetchOne(Note::class);
        $this->assertEquals(['id' => 4, 'title' => 'Four', 'tags' => [new Tag(1, 'php')]], get_object_vars($one));
        $page = $db->table('rel_notes')->with('author')->orderBy('id', 'desc')->page(1, 2, Note::class);
        $this->assertSame(['Four', 'Three'], array_map(fn (Note $n) => $n->title, $page->data));
        $this->assertSame([2, null], array_map(fn (Note $n) => $n->author?->id, $page->data));
        $cursor = $db->table('rel_notes')->with('comments')->orderBy('id')->cursorPage(null, 2, Note::class);
        $this->assertSame([2, 0], array_map(fn (Note $n) => count($n->comments), $cursor->data));
        $this->assertFalse(isset($cursor->data[0]->comments[0]->user), "A comment's user loads only when named as comments.user.");
    }

    #[DataProvider('drivers')]
    public function test_cursor_pages_walk_the_whole_order_without_gaps_or_repeats(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, ['driver_events' => 'id {id}, day varchar(10) not null, kind varchar(10) not null, archived boolean not null']);

        // Ten rows on three days, so most rows tie on the first order column.
        foreach (range(1, 10) as $n) {
            $db->insert('driver_events', ['day' => '2026-12-0'.(1 + $n % 3), 'kind' => $n % 2 ? 'odd' : 'even', 'archived' => $n === 7]);
        }

        $orders = [
            'day desc, id desc' => [['day', 'desc'], ['id', 'desc']],
            'kind asc, id desc' => [['kind', 'asc'], ['id', 'desc']],
            'id asc' => [['id', 'asc']],
        ];

        foreach ($orders as $label => $order) {
            $query = function () use ($db, $order) {
                $query = $db->table('driver_events')->where('archived', false);
                foreach ($order as [$column, $direction]) {
                    $query->orderBy($column, $direction);
                }

                return $query;
            };

            $expected = array_map('intval', array_column($query()->get(), 'id'));
            $walked = [];
            $cursor = null;
            $pages = 0;

            do {
                $page = $query()->cursorPage($cursor, 3);
                $walked = [...$walked, ...array_map(fn (array $row) => (int) $row['id'], $page->data)];
                $cursor = $page->meta->nextCursor;
            } while ($cursor !== null && ++$pages < 10);

            $this->assertSame($expected, $walked, "Pages ordered by $label cover every row once, in order.");
            $this->assertCount(9, $walked, 'The where() still applies alongside the cursor.');
        }

        // Rows added before the cursor don't shift the pages after it.
        $first = $db->table('driver_events')->orderBy('id', 'desc')->cursorPage(null, 4);
        $db->insert('driver_events', ['day' => '2026-12-09', 'kind' => 'odd', 'archived' => false]);
        $second = $db->table('driver_events')->orderBy('id', 'desc')->cursorPage($first->meta->nextCursor, 4);
        $this->assertSame([6, 5, 4, 3], array_map('intval', array_column($second->data, 'id')));
    }

    #[DataProvider('drivers')]
    public function test_the_database_cache_stores_values_and_counts_hits_in_windows(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, ['driver_cache' => 'name varchar(255) primary key, value text not null, expires_at bigint']);
        $store = new DatabaseStore($db, 'driver_cache');

        $store->put('rates', ['eur' => 1.17], 60);
        $store->put('rates', ['eur' => 1.18], 60);
        $store->put('stale', 'old', -1);
        $this->assertSame([['eur' => 1.18], null], [$store->get('rates'), $store->get('stale')]);
        $store->forget('rates');
        $this->assertNull($store->get('rates'));

        $this->assertSame([1, 2, 3], [$store->increment('hits', 60), $store->increment('hits', 60), $store->increment('hits', 60)]);
        // A window that ended starts again at 1.
        $db->execute('update driver_cache set expires_at = ? where name = ?', [time() - 1, 'hits']);
        $this->assertSame([1, 2], [$store->increment('hits', 60), $store->increment('hits', 60)]);

        // Pruning deletes only what expired: here, the stale value.
        $store->put('forever', 'kept', null);
        $this->assertSame(1, $store->prune());
        $this->assertSame(['forever', 'hits'], array_column($db->select('select name from driver_cache order by name'), 'name'));
    }

    #[DataProvider('drivers')]
    public function test_the_database_queue_claims_releases_fails_and_retries_jobs(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, [
            'driver_jobs' => 'id {id}, queue varchar(255) not null, payload text not null, attempts integer not null default 0, available_at bigint not null, reserved_at bigint, created_at bigint not null',
            'driver_failed_jobs' => 'id {id}, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null',
        ]);
        $queue = new Queue(new Application(sys_get_temp_dir().'/legaci-drivers'), $db, ['table' => 'driver_jobs', 'failed_table' => 'driver_failed_jobs', 'retry_after' => 60]);

        $first = (int) $queue->push(new RecordNote('a'));
        $queue->push(new RecordNote('b'));
        $queue->push(new RecordNote('later'), delay: 60);

        $claimed = $queue->reserve('default');
        $this->assertSame([$first, 1], [$claimed['id'], $claimed['attempts']]);
        $this->assertSame('b', unserialize($queue->reserve('default')['payload'])->note, 'A second worker gets the next job.');
        $this->assertNull($queue->reserve('default'), 'The delayed job waits.');

        $queue->release($claimed, 0);
        $this->assertSame([$first, 2], [($again = $queue->reserve('default'))['id'], $again['attempts']]);

        $queue->fail($again, new \RuntimeException('Card declined.'));
        $this->assertSame(['Card declined.'], array_map(fn (array $row) => explode("\n", explode(': ', $row['exception'], 2)[1])[0], $queue->failed()));
        $this->assertSame(1, $queue->retry());
        $this->assertSame([], $queue->failed());
        $this->assertSame(3, (int) $db->scalar('select count(*) from driver_jobs'));
    }

    #[DataProvider('drivers')]
    public function test_migrations_run_in_batches_and_roll_back(string $driver): void
    {
        $db = $this->connect($driver);
        $dir = sys_get_temp_dir().'/legaci-driver-migrations-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tables($db, ['migrations' => "name varchar(255) primary key, ran_at varchar(32) not null"]);
        $db->pdo()->exec('drop table if exists driver_tags');
        // A migrations table from before batches, which run() upgrades.
        $db->insert('migrations', ['name' => '2026_01_01_000000_old', 'ran_at' => '2026-01-01']);

        file_put_contents("$dir/2026_12_17_000001_create_driver_tags.sql", "create table driver_tags (name varchar(255) not null);\n-- down\ndrop table driver_tags;");
        file_put_contents("$dir/2026_12_17_000002_add_color.sql", "alter table driver_tags add column color varchar(20);\n-- down\nalter table driver_tags drop column color;");
        // This driver's own file replaces the shared one; other drivers' files are ignored.
        file_put_contents("$dir/2026_12_17_000001_create_driver_tags.$driver.sql", "create table driver_tags (name varchar(255) not null, driver varchar(10) default '$driver');\n-- down\ndrop table driver_tags;");
        file_put_contents("$dir/2026_12_17_000001_create_driver_tags.".($driver === 'mysql' ? 'pgsql' : 'mysql').'.sql', 'this is not SQL;');
        $migrator = new Migrator($db, [$dir]);

        $this->assertSame(['2026_12_17_000001_create_driver_tags', '2026_12_17_000002_add_color'], $migrator->run());
        $db->insert('driver_tags', ['name' => 'red', 'color' => '#f00']);
        $this->assertSame($driver, $db->scalar('select driver from driver_tags'));
        $this->assertSame(['2026_12_17_000002_add_color', '2026_12_17_000001_create_driver_tags'], $migrator->rollback());
        $this->assertSame(['2026_01_01_000000_old'], array_column($db->select('select name from migrations'), 'name'));
        $this->assertSame(['2026_12_17_000001_create_driver_tags', '2026_12_17_000002_add_color'], $migrator->run(), 'Rolled back, they run again.');

        // A migration with files only for other databases can't run here.
        file_put_contents("$dir/2026_12_17_000003_add_index.".($driver === 'mysql' ? 'pgsql' : 'mysql').'.sql', 'create index tags_name on driver_tags (name);');
        try {
            $migrator->run();
            $this->fail('Ran without a file for this database.');
        } catch (\LogicException $e) {
            $this->assertSame("Migration [2026_12_17_000003_add_index] has files only for other databases; add 2026_12_17_000003_add_index.$driver.sql or 2026_12_17_000003_add_index.sql.", $e->getMessage());
        }

        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        $db->pdo()->exec('drop table driver_tags');
        $db->pdo()->exec('drop table migrations');
    }

    #[DataProvider('drivers')]
    public function test_tokens_sign_users_in_and_auth_loads_them(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, [
            'driver_users' => 'id {id}, name varchar(255) not null',
            'api_tokens' => 'id {id}, user_id bigint not null, name varchar(255) not null, hash char(64) not null unique, created_at varchar(32) not null, last_used_at varchar(32)',
        ]);
        $id = $db->insert('driver_users', ['name' => 'Ada']);
        $tokens = new Tokens($db);
        $token = $tokens->issue($id);

        $this->assertSame((int) $id, (int) $tokens->userId($token));
        $this->assertNotNull($db->scalar('select last_used_at from api_tokens'));

        $auth = new Auth($db, new Repository(['auth' => ['user' => DriverUser::class, 'table' => 'driver_users']]));
        $auth->login($tokens->verify($token));
        $this->assertEquals(new DriverUser((int) $id, 'Ada'), $auth->user());

        $this->assertTrue($tokens->revoke($token));
        $this->assertNull($tokens->userId($token));
        $db->pdo()->exec('drop table api_tokens');
    }

    #[DataProvider('drivers')]
    public function test_tenancy_scopes_queries_and_checks_members(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, [
            'driver_tenants' => 'id {id}, slug varchar(64) not null unique',
            'driver_members' => 'user_id bigint not null, tenant_id bigint not null',
            'driver_notes' => 'id {id}, tenant_id bigint not null, title varchar(255) not null',
        ]);
        $acme = $db->insert('driver_tenants', ['slug' => 'acme']);
        $globex = $db->insert('driver_tenants', ['slug' => 'globex']);
        $db->insert('driver_members', ['user_id' => 7, 'tenant_id' => $globex]);
        $db->insert('driver_notes', ['tenant_id' => $acme, 'title' => 'Acme plan']);

        $tenancy = new Tenancy($db, ['table' => 'driver_tenants', 'tables' => ['driver_notes'], 'members' => ['table' => 'driver_members', 'user' => 'user_id']]);
        $db->useTenancy($tenancy);

        $tenancy->run($tenancy->find('globex'), function () use ($db, $tenancy) {
            $notes = fn () => $db->table('driver_notes');
            $notes()->insert(['title' => 'Globex plan']);
            $notes()->insert(['title' => 'Globex budget']);

            $this->assertSame(['Globex plan', 'Globex budget'], array_column($notes()->orderBy('id')->get(), 'title'));
            $this->assertSame(1, $notes()->where('title', 'Globex budget')->update(['title' => 'Globex costs']));
            $this->assertSame(1, $notes()->where('title', 'like', 'Acme%')->withoutTenant()->count());
            $this->assertSame(0, $notes()->where('title', 'Acme plan')->delete(), "Globex can't delete Acme's note.");
            $this->assertSame(2, $notes()->count());

            $auth = new Auth($db, new Repository([]));
            $auth->login(new Identity(7));
            $tenancy->authorize($auth);
            $auth->login(new Identity(8));
            $this->expectException(AuthorizationException::class);
            $tenancy->authorize($auth);
        });
    }

    #[DataProvider('drivers')]
    public function test_filters_and_sorts_match_text_and_order_the_same_way(string $driver): void
    {
        $db = $this->connect($driver);
        $this->tables($db, ['driver_tickets' => 'id {id}, status varchar(16) not null, title varchar(255) not null, created_at varchar(32) not null']);

        foreach ([['draft', 'Plan Q1'], ['review', '100% done'], ['draft', 'plan budget'], ['review', '100 done_ish']] as [$status, $title]) {
            $db->insert('driver_tickets', ['status' => $status, 'title' => $title, 'created_at' => '2026-01-05 09:00:00']);
        }

        $ids = fn (array $values) => array_map('intval', array_column($db->table('driver_tickets')->filter(new \Tests\Feature\TicketQuery(...$values))->get(), 'id'));

        $this->assertSame([3, 1], $ids(['title' => 'PLAN']), 'Contains ignores case on every database.');
        $this->assertSame([2], $ids(['title' => '100%']));
        $this->assertSame([4], $ids(['title' => 'e_i']));
        $this->assertSame([], $ids(['title' => 'x!']));
        $this->assertSame([3, 1], $ids(['status' => [\Tests\Feature\TicketStatus::Draft]]), 'Equal dates fall back to the id, descending.');
        $this->assertSame([1, 3], $ids(['status' => [\Tests\Feature\TicketStatus::Draft], 'sort' => 'date']));
    }
}
