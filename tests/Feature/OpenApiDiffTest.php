<?php

namespace Tests\Feature\Diff;

use DateTimeImmutable;
use Legaci\Database\Filter;
use Legaci\Database\Sort;
use Legaci\Http\Input;
use Legaci\Routing\Attributes\Delete;
use Legaci\Routing\Attributes\Deprecated;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Validation\Rules\Length;
use Legaci\Validation\Rules\ListOf;

enum Status: string
{
    case Draft = 'draft';
    case Done = 'done';
}

enum StatusV2: string
{
    case Draft = 'draft';
    case Done = 'done';
    case Archived = 'archived';
}

// Release 1: what clients were built from.

final class NoteV1
{
    /** @param list<string> $tags */
    public function __construct(
        public int $id,
        public string $title,
        public ?string $body,
        public Status $status,
        public DateTimeImmutable $createdAt,
        #[ListOf('string')] public array $tags,
        public ?NoteV1 $parent = null,
    ) {
    }
}

final class CreateNoteV1 implements Input
{
    public function __construct(
        #[Length(max: 200)] public string $title,
        public ?string $body = null,
        public Status $status = Status::Draft,
    ) {
    }
}

final class NoteQueryV1 implements Input
{
    public function __construct(
        #[Filter] public ?Status $status = null,
        #[Sort(['title', 'date' => 'created_at'])] public string $sort = '-date',
    ) {
    }
}

final class NotesV1
{
    #[Get('/notes', name: 'notes.index')]
    #[ListOf(NoteV1::class)]
    public function index(NoteQueryV1 $query): array
    {
        return [];
    }

    #[Post('/notes', name: 'notes.store', status: 201)]
    public function store(CreateNoteV1 $input): NoteV1
    {
        throw new \LogicException('Never called.');
    }

    #[Get('/notes/{id}', name: 'notes.show')]
    public function show(int $id): NoteV1
    {
        throw new \LogicException('Never called.');
    }

    #[Delete('/notes/{id}', name: 'notes.destroy')]
    #[Deprecated(since: '2026-01-01', sunset: '2026-06-01')]
    public function destroy(int $id): void
    {
    }

    #[Get('/legacy', name: 'legacy')]
    #[Deprecated(since: '2026-12-01', sunset: '2099-06-30')]
    public function legacy(): array
    {
        return [];
    }

    #[Get('/old', name: 'old')]
    public function old(): array
    {
        return [];
    }
}

// Release 2: the app now.

final class NoteV2
{
    public function __construct(
        public int $id,
        public ?string $title,
        public string $body,
        public StatusV2 $status,
        public DateTimeImmutable $createdAt,
        public bool $pinned,
        public ?NoteV2 $parent = null,
    ) {
    }
}

final class CreateNoteV2 implements Input
{
    public function __construct(
        #[Length(max: 100)] public string $title,
        public string $body,
        public StatusV2 $status = StatusV2::Draft,
        public ?bool $pinned = null,
    ) {
    }
}

final class NoteQueryV2 implements Input
{
    public function __construct(
        #[Filter] public ?Status $status = null,
        #[Sort(['title'])] public string $sort = 'title',
        public ?string $q = null,
    ) {
    }
}

final class NotesV2
{
    #[Get('/notes', name: 'notes.index')]
    #[ListOf(NoteV2::class)]
    public function index(NoteQueryV2 $query): array
    {
        return [];
    }

    #[Post('/notes', name: 'notes.store', status: 201, middleware: 'auth')]
    public function store(CreateNoteV2 $input): NoteV2
    {
        throw new \LogicException('Never called.');
    }

    #[Get('/notes/{note}', name: 'notes.show')]
    public function show(int $note): NoteV2
    {
        throw new \LogicException('Never called.');
    }

    #[Get('/search', name: 'search')]
    public function search(): array
    {
        return [];
    }
}

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\OpenApi\Change;
use Legaci\OpenApi\Diff;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Diff\NotesV1;
use Tests\Feature\Diff\NotesV2;

class OpenApiDiffTest extends TestCase
{
    /**
     * @param  class-string  $controller
     */
    private function app(string $controller): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-diff-test');
        config(['app.field_case' => 'snake']);
        $app->make(Router::class)->registerController($controller);

        return $app;
    }

    /**
     * @param  class-string  $controller
     */
    private function document(string $controller): array
    {
        return json_decode(json_encode($this->app($controller)->make(Generator::class)->generate()), true);
    }

    public function test_it_sorts_every_change_between_two_releases_by_whether_it_breaks_clients(): void
    {
        $changes = (new Diff())->compare($this->document(NotesV1::class), $this->document(NotesV2::class), '2026-12-21');
        $lines = fn (string $kind) => array_values(array_map('strval', array_filter($changes, fn (Change $change) => $change->kind === $kind)));

        $this->assertEqualsCanonicalizing([
            // Responses promise less: a field may be null, gone, or hold a new value.
            'GET /notes · response 200: [].title: Can now be null.',
            'GET /notes · response 200: [].status: Can now be "archived", which clients may not handle.',
            'GET /notes · response 200: [].tags: Removed.',
            'GET /notes · query parameter sort: Can no longer sort by date.',
            'POST /notes: Now requires authentication.',
            'POST /notes · request body: title: maxLength is now 100, down from 200.',
            'POST /notes · request body: body: Now required.',
            'POST /notes · request body: body: No longer accepts null.',
            'POST /notes · response 201: title: Can now be null.',
            'POST /notes · response 201: status: Can now be "archived", which clients may not handle.',
            'POST /notes · response 201: tags: Removed.',
            'GET /notes/{note} · response 200: title: Can now be null.',
            'GET /notes/{note} · response 200: status: Can now be "archived", which clients may not handle.',
            'GET /notes/{note} · response 200: tags: Removed.',
            'GET /legacy: Removed while deprecated, but before its sunset on 2099-06-30.',
            'GET /old: Removed.',
        ], $lines(Change::BREAKING));

        $this->assertSame(['DELETE /notes/{id}: Removed after its sunset on 2026-06-01.'], $lines(Change::SUNSET));

        $this->assertEqualsCanonicalizing([
            'GET /notes · response 200: [].pinned: Added.',
            'GET /notes · query parameter sort: Default changed from "-date" to "title", so clients that leave it out get different results.',
            'GET /notes · query parameter q: Added.',
            'POST /notes · request body: status: Also accepts "archived".',
            'POST /notes · request body: pinned: Added.',
            'POST /notes: Can now answer 401.',
            'POST /notes · response 201: pinned: Added.',
            'GET /notes/{note} · response 200: pinned: Added.',
            'GET /search: Added.',
        ], $lines(Change::COMPATIBLE));
    }

    public function test_the_same_document_has_no_changes_and_old_clients_survive_a_newer_server(): void
    {
        $this->assertSame([], (new Diff())->compare($this->document(NotesV2::class), $this->document(NotesV2::class)));

        // Directions matter: a v2 client against the v1 server breaks too, in other ways.
        $backwards = (new Diff())->compare($this->document(NotesV2::class), $this->document(NotesV1::class), '2026-12-21');
        $this->assertContains('GET /notes · response 200: [].pinned: Removed.', array_map('strval', $backwards));
        $this->assertContains('POST /notes · request body: pinned: Removed; clients that send it are ignored.', array_map('strval', $backwards));
    }

    public function test_numbers_widen_safely_in_requests_but_not_in_responses(): void
    {
        $document = fn (string $in, string $out) => ['paths' => ['/sum' => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['n' => ['type' => $in]]]]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['n' => ['type' => $out]], 'required' => ['n']]]]]],
        ]]]];

        $this->assertSame([], (new Diff())->compare($document('integer', 'number'), $document('number', 'integer')));
        $this->assertSame([
            'POST /sum · request body: n: Type changed from number to integer.',
            'POST /sum · response 200: n: Type changed from integer to number.',
        ], array_map('strval', (new Diff())->compare($document('number', 'integer'), $document('integer', 'number'))));
    }

    public function test_the_command_fails_on_breaking_changes_and_passes_otherwise(): void
    {
        $base = sys_get_temp_dir().'/legaci-diff-base.json';
        file_put_contents($base, json_encode($this->document(NotesV1::class)));

        $run = function (Application $app, array $arguments) use ($base): array {
            $console = $app->make(ConsoleKernel::class);
            $code = $console->call('openapi:diff', ['base' => $base] + $arguments);

            return [$code, $console->output()];
        };

        [$code, $output] = $run($this->app(NotesV2::class), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("Breaking changes:\n  GET /notes · query parameter sort: Can no longer sort by date.\n  GET /notes · response 200: [].title: Can now be null.", $output);
        $this->assertStringContainsString("Removed after their sunset:\n  DELETE /notes/{id}: Removed after its sunset on 2026-06-01.", $output);
        $this->assertStringContainsString('16 changes can break existing clients.', $output);

        [$code, $output] = $run($this->app(NotesV1::class), []);
        $this->assertSame([0, 'No changes.'], [$code, trim($output)]);

        [$code, $output] = $run($this->app(NotesV1::class), ['--against' => '/nope.json']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("[/nope.json] isn't an OpenAPI document", $output);
    }
}

