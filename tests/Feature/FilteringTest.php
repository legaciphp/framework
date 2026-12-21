<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Database\Filter;
use Legaci\Database\Sort;
use Legaci\Http\Input;
use Legaci\OpenApi\Generator;
use Legaci\Pagination\CursorInput;
use Legaci\Pagination\CursorPage;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\TestCase;

enum TicketStatus: string
{
    case Draft = 'draft';
    case Review = 'review';
    case Done = 'done';
}

final class TicketQuery implements Input
{
    public function __construct(
        #[Filter, ListOf(TicketStatus::class)] public array $status = [],
        #[Filter('status', op: '!='), ListOf(TicketStatus::class)] public array $notStatus = [],
        #[Filter(op: 'contains')] public ?string $title = null,
        #[Filter('title', op: 'starts_with')] public ?string $prefix = null,
        #[Filter('created_at', op: '>=')] public ?DateTimeImmutable $since = null,
        #[Sort(['title', 'date' => 'created_at'])] public string $sort = '-date',
    ) {
    }
}

final class TicketRow
{
    public function __construct(public int $id, public string $title)
    {
    }
}

final class TicketController
{
    #[Get('/tickets', name: 'tickets.index')]
    #[ListOf(TicketRow::class)]
    public function index(TicketQuery $query, CursorInput $page, Connection $db): CursorPage
    {
        return $db->table('tickets')->filter($query)->cursorPage($page->cursor, $page->perPage, TicketRow::class);
    }
}

class FilteringTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-filtering-test');
        config(['app.field_case' => 'snake']);
        $app->make(Router::class)->registerController(TicketController::class);

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table tickets (id integer primary key, status text not null, title text not null, created_at text not null)');
        foreach ([
            [1, 'draft', 'Plan Q1', '2026-01-05 09:00:00'],
            [2, 'review', '100% done', '2026-01-05 09:00:00'],
            [3, 'draft', 'plan budget', '2026-02-01 00:00:00'],
            [4, 'done', 'Shipping plan', '2026-03-01 12:00:00'],
            [5, 'review', '100 done_ish', '2026-01-05 09:00:00'],
        ] as [$id, $status, $title, $created]) {
            $db->insert('tickets', ['id' => $id, 'status' => $status, 'title' => $title, 'created_at' => $created]);
        }
        $app->instance(Connection::class, $db);

        return $app;
    }

    /**
     * @return list<int>
     */
    private function ids(array $query): array
    {
        return array_column($this->get('/tickets', $query + ['per_page' => 100])->assertOk()->json('data'), 'id');
    }

    public function test_filters_apply_only_when_sent_and_bind_typed_values(): void
    {
        // Newest first by default, and rows with the same date newest ID first.
        $this->assertSame([4, 3, 5, 2, 1], $this->ids([]));
        $this->assertSame([3, 5, 2, 1], $this->ids(['status' => ['draft', 'review']]));
        $this->assertSame([3, 1], $this->ids(['status' => ['draft']]));
        $this->assertSame([5, 2], $this->ids(['not_status' => ['draft', 'done']]));
        $this->assertSame([4, 3], $this->ids(['since' => '2026-02-01']), 'from includes the boundary');
        $this->assertSame([3, 1], $this->ids(['status' => ['draft'], 'since' => '2026-01-01']), 'filters combine with and');
    }

    public function test_text_filters_ignore_case_and_treat_wildcards_as_text(): void
    {
        $this->assertSame([4, 3, 1], $this->ids(['title' => 'PLAN']));
        $this->assertSame([3, 1], $this->ids(['prefix' => 'plan']));
        $this->assertSame([2], $this->ids(['title' => '100%']));
        $this->assertSame([], $this->ids(['title' => '0_d']), 'An underscore matches only an underscore.');
        $this->assertSame([5], $this->ids(['title' => 'e_i']));
        $this->assertSame([], $this->ids(['title' => 'x!']));
    }

    public function test_sort_takes_several_keys_and_refuses_anything_else(): void
    {
        $this->assertSame([5, 2, 1, 3, 4], $this->ids(['sort' => 'date,title']));
        $this->assertSame([1, 2, 5, 3, 4], $this->ids(['sort' => 'date,-title']));
        $this->assertSame([3, 4, 1, 2, 5], $this->ids(['sort' => '-title']), 'SQLite compares text byte by byte, so lowercase sorts after uppercase.');

        foreach (['id', 'created_at', '--date', 'date,date', 'date,', '-date;drop table tickets'] as $sort) {
            $this->get('/tickets', ['sort' => $sort])->assertInvalid(['sort' => 'Sort by title or date, with - in front for descending; separate several with commas.']);
        }

        $this->get('/tickets', ['status' => ['open']])->assertInvalid(['status.0' => 'Must be one of: draft, review, done.']);
    }

    public function test_cursor_pages_walk_a_sorted_list_with_ties_without_gaps_or_repeats(): void
    {
        foreach (['-date', 'date', 'date,-title'] as $sort) {
            $seen = [];
            $cursor = null;

            do {
                $response = $this->get('/tickets', ['sort' => $sort, 'per_page' => 2] + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
                array_push($seen, ...array_column($response->json('data'), 'id'));
                $cursor = $response->json('meta.next_cursor');
            } while ($cursor !== null);

            $this->assertSame($this->ids(['sort' => $sort]), $seen, "Pages sorted by $sort");
        }
    }

    public function test_openapi_and_the_client_describe_the_filters_and_sort_keys(): void
    {
        $parameters = array_column(json_decode(json_encode($this->app()->make(Generator::class)->generate()), true)['paths']['/tickets']['get']['parameters'], null, 'name');
        $sort = $parameters['sort']['schema'];

        $this->assertSame(['title', 'date'], $sort['x-legaci-sort']);
        $this->assertSame('-date', $sort['default']);
        $this->assertSame('Matches values that contain this text, in any case.', $parameters['title']['schema']['description']);
        $this->assertSame('Matches none of these values.', $parameters['not_status']['schema']['description']);

        // The pattern agrees with the validator.
        foreach (['date' => 1, '-title,date' => 1, 'title,-date' => 1, 'date,date' => 1, 'id' => 0, '--date' => 0, 'date,' => 0] as $value => $matches) {
            $this->assertSame($matches, preg_match('/'.$sort['pattern'].'/', $value), $value);
        }

        $this->assertStringContainsString('sort?: Sort<"title" | "date">;', $this->app()->make(TypeScriptGenerator::class)->generate());
    }

    public function test_sort_attribute_maps_keys_and_ends_with_a_unique_column(): void
    {
        $this->assertSame([['created_at', 'desc'], ['title', 'asc'], ['id', 'asc']], (new Sort(['title', 'date' => 'created_at']))->orders('-date,title'));
        $this->assertSame([['id', 'desc']], (new Sort(['id']))->orders('-id'));
        $this->assertSame([['title', 'asc']], (new Sort(['title'], unique: null))->orders('title'));
    }
}
