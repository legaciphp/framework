<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Core\Application;
use Legaci\Http\Exceptions\Problem;
use Legaci\Http\Input;
use Legaci\OpenApi\Generator;
use Legaci\Pagination\Page;
use Legaci\Routing\Attributes\Delete;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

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
    #[Get('/snapshots/{id}', errors: [404])]
    public function show(int $id): Snapshot
    {
        $id === 404 && abort(404);
        $earlier = new Snapshot(1, 0.5, false, 'first', Mood::Busy, new DateTimeImmutable('2026-12-01T08:00:00+02:00'), [], null, new \stdClass());

        return new Snapshot($id, 2.0, true, null, Mood::Calm, new DateTimeImmutable('2026-12-19T10:30:00Z'), ['a', 'b'], $earlier, (object) []);
    }

    #[Post('/snapshots/{id}/hold', errors: [409])]
    public function hold(int $id): void
    {
        throw new Problem(409, 'https://example.com/problems/held', 'The snapshot is held.', extensions: ['holder' => 'Ada']);
    }

    #[Post('/snapshots')]
    public function store(SnapshotInput $input): void
    {
    }

    /**
     * Answers 404 without declaring it.
     */
    #[Delete('/snapshots/{id}')]
    public function destroy(int $id): void
    {
        $id === 404 && abort(404);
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
        $router = $app->make(Router::class);
        $router->registerController(SnapshotController::class);
        $router->get('/untyped', fn () => 'plain text');
        $router->get('/scalars/count', fn (): int => 0);
        $router->get('/scalars/ratio', fn (): float => 2.5);
        $router->get('/scalars/done', fn (): bool => false);
        $router->get('/scalars/name', fn (): string => '42');
        $router->get('/page', fn (): Response => new Response('<p>Hi</p>', 202, ['Content-Type' => 'text/html']));

        return $app;
    }

    public function test_every_response_that_keeps_the_contract_passes(): void
    {
        $this->get('/snapshots/7')->assertOk();
        $this->get('/snapshots/404')->assertNotFound();
        $this->post('/snapshots/7/hold')->assertStatus(409)->assertJson(['type' => 'https://example.com/problems/held', 'holder' => 'Ada']);
        $this->post('/snapshots', [])->assertInvalid(['note']);
        $this->delete('/snapshots/7')->assertNoContent();

        // Untyped and Response-returning actions document no exact shape.
        $this->get('/untyped')->assertOk();
        $this->get('/page')->assertStatus(202);

        // No route matched, so there's no operation to check.
        $this->get('/nowhere')->assertNotFound();
    }

    public function test_numbers_and_booleans_are_json_and_strings_stay_text(): void
    {
        // Each response is also checked against its documented type, which failed for 0 sent as text.
        $count = $this->get('/scalars/count')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertSame(['0', 0], [$count->response->getContent(), $count->json()]);
        $this->assertSame('2.5', $this->get('/scalars/ratio')->response->getContent());
        $this->assertSame('false', $this->get('/scalars/done')->response->getContent(), 'false is a body, not an empty response.');

        $name = $this->get('/scalars/name')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame('42', $name->response->getContent(), 'A string of digits stays a string.');
    }

    public function test_declared_errors_are_documented_and_must_be_error_statuses(): void
    {
        $responses = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true)['paths']['/snapshots/{id}']['get']['responses'];

        $this->assertSame(['200', '404'], array_map('strval', array_keys($responses)));
        $this->assertSame(['description' => 'Not Found', 'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]]], $responses['404']);

        $this->expectExceptionMessage('Route errors must be HTTP error statuses from 400 to 599, got "404".');
        $this->app()->make(Router::class)->get('/broken', fn () => null)->errors(['404']);
    }

    public function test_each_field_that_breaks_the_schema_is_reported(): void
    {
        $failure = $this->contractFailure(fn () => $this->get('/ships'));

        $this->assertStringContainsString('body.data.0.id: expected integer, got string.', $failure);
        $this->assertStringContainsString('body.data.0: missing the required field "active".', $failure);
        $this->assertStringContainsString('body.data.0: "password_hash" isn\'t in the schema.', $failure);
        $this->assertStringNotContainsString('body.meta', $failure);
    }

    public function test_an_undeclared_error_status_breaks_the_contract(): void
    {
        $this->assertStringContainsString('The operation documents no 404 response; it documents 204.', $this->contractFailure(fn () => $this->delete('/snapshots/404')));
    }

    public function test_a_test_can_turn_the_checks_off_and_still_assert_explicitly(): void
    {
        $response = $this->withoutContractChecks()->get('/ships')->assertOk();

        $this->assertStringContainsString('"password_hash" isn\'t in the schema.', $this->contractFailure(fn () => $response->assertMatchesOpenApi()));
    }

    private function contractFailure(callable $send): string
    {
        try {
            $send();
        } catch (ExpectationFailedException $e) {
            return $e->getMessage();
        }

        $this->fail('The response should break the contract.');
    }
}
