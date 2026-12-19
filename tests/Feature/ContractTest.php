<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Core\Application;
use Legaci\Http\Input;
use Legaci\Pagination\Page;
use Legaci\Routing\Attributes\Delete;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use Legaci\Testing\TestResponse;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

enum Mood: string
{
    case Calm = 'calm';
    case Busy = 'busy';
}

final class Snapshot
{
    public function __construct(
        public int $id,
        public float $score,
        public bool $active,
        public ?string $note,
        public Mood $mood,
        public DateTimeImmutable $takenAt,
        #[ListOf('string')] public array $tags,
        public ?Snapshot $previous,
        public object $extra,
    ) {
    }
}

final class SnapshotInput implements Input
{
    public function __construct(public string $note)
    {
    }
}

final class ShipRow
{
    public function __construct(public int $id, public string $name, public bool $active)
    {
    }
}

final class SnapshotController
{
    #[Get('/snapshots/{id}')]
    public function show(int $id): Snapshot
    {
        $id === 404 && abort(404);
        $earlier = new Snapshot(1, 0.5, false, 'first', Mood::Busy, new DateTimeImmutable('2026-12-01T08:00:00+02:00'), [], null, new \stdClass());

        return new Snapshot($id, 2.0, true, null, Mood::Calm, new DateTimeImmutable('2026-12-19T10:30:00Z'), ['a', 'b'], $earlier, (object) []);
    }

    #[Post('/snapshots')]
    public function store(SnapshotInput $input): void
    {
    }

    #[Delete('/snapshots/{id}')]
    public function destroy(int $id): void
    {
    }

    /**
     * Rows straight from the database, not mapped into ShipRow.
     */
    #[Get('/ships')]
    #[ListOf(ShipRow::class)]
    public function ships(): Page
    {
        return Page::of([['id' => '3', 'name' => 'Three', 'password_hash' => 'x']], 1, 1, 15);
    }
}

class ContractTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-contract-test');
        config(['app.field_case' => 'snake']);
        $app->make(Router::class)->registerController(SnapshotController::class);

        return $app;
    }

    public function test_responses_that_keep_the_contract_pass(): void
    {
        $this->get('/snapshots/7')->assertOk()->assertMatchesOpenApi();
        $this->post('/snapshots', [])->assertInvalid(['note'])->assertMatchesOpenApi();
        $this->delete('/snapshots/7')->assertNoContent()->assertMatchesOpenApi();
    }

    public function test_each_field_that_breaks_the_schema_is_reported(): void
    {
        $failure = $this->contractFailure($this->get('/ships')->assertOk());

        $this->assertStringContainsString('body.data.0.id: expected integer, got string.', $failure);
        $this->assertStringContainsString('body.data.0: missing the required field "active".', $failure);
        $this->assertStringContainsString('body.data.0: "password_hash" isn\'t in the schema.', $failure);
        $this->assertStringNotContainsString('body.meta', $failure);
    }

    public function test_an_undocumented_status_or_an_unmatched_route_breaks_it(): void
    {
        $this->assertStringContainsString('The operation documents no 404 response; it documents 200.', $this->contractFailure($this->get('/snapshots/404')));
        $this->assertStringContainsString('No route matched the request', $this->contractFailure($this->get('/nowhere')));
    }

    private function contractFailure(TestResponse $response): string
    {
        try {
            $response->assertMatchesOpenApi();
        } catch (ExpectationFailedException $e) {
            return $e->getMessage();
        }

        $this->fail('The response should break the contract.');
    }
}
