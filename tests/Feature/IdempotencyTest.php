<?php

namespace Tests\Feature;

use Closure;
use Legaci\Core\Application;
use Legaci\Http\Idempotent;
use Legaci\Http\Input;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Charge
{
    public function __construct(public int $id, public int $amount)
    {
    }
}

final class ChargeInput implements Input
{
    public function __construct(public int $amount)
    {
    }
}

final class ChargeController
{
    public static int $charges = 0;

    public static ?Closure $during = null;

    #[Post('/charges', name: 'charges.store', status: 201)]
    #[Idempotent]
    public function store(ChargeInput $input): Charge
    {
        if (self::$during !== null) {
            (self::$during)();
        }

        return new Charge(++self::$charges, $input->amount);
    }

    #[Post('/refunds', name: 'refunds.store', middleware: 'auth', status: 201)]
    #[Idempotent(required: true)]
    public function refund(ChargeInput $input): Charge
    {
        return new Charge(++self::$charges, -$input->amount);
    }

    #[Post('/failing-charges', name: 'charges.failing')]
    #[Idempotent]
    public function failing(): Charge
    {
        self::$charges++;

        throw new RuntimeException('The payment provider is down.');
    }

    #[Get('/charges', name: 'charges.index')]
    public function index(): array
    {
        return [];
    }
}

class IdempotencyTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        [ChargeController::$charges, ChargeController::$during] = [0, null];
        $app = new Application(sys_get_temp_dir().'/legaci-idempotency-test');
        config(['auth' => ['tokens' => 'jwt', 'jwt' => ['secret' => 'idempotency-test']]]);
        $app->make(Router::class)->registerController(ChargeController::class);

        return $app;
    }

    public function test_a_retry_with_the_same_key_gets_the_first_response_without_running_again(): void
    {
        $first = $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $retry = $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(1, ChargeController::$charges);
        $this->assertSame($first->response->getContent(), $retry->response->getContent());
        $this->assertSame('application/json', $retry->response->headers->get('Content-Type'));
    }

    public function test_requests_without_a_key_or_with_new_keys_run_every_time(): void
    {
        $this->post('/charges', ['amount' => 500])->assertJsonPath('id', 1);
        $this->post('/charges', ['amount' => 500])->assertJsonPath('id', 2);
        $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'a'])->assertJsonPath('id', 3);
        $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'b'])->assertJsonPath('id', 4);
    }

    public function test_reusing_a_key_for_a_different_request_answers_422(): void
    {
        $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated();

        $this->post('/charges', ['amount' => 900], ['Idempotency-Key' => 'k1'])
            ->assertInvalid(['Idempotency-Key' => 'This Idempotency-Key was already used for a different request; send a new key.']);
        $this->assertSame(1, ChargeController::$charges);
    }

    public function test_a_retry_while_the_first_request_runs_answers_409(): void
    {
        $retry = null;
        $this->app();
        ChargeController::$during = function () use (&$retry) {
            ChargeController::$during = null;
            $retry = $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1']);
        };

        $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated();

        $retry->assertStatus(409);
        $this->assertSame(1, ChargeController::$charges);

        // Once the first finishes, a retry gets its response.
        $this->post('/charges', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertHeader('Idempotent-Replayed', 'true');
    }

    public function test_a_failed_request_is_not_kept_so_a_retry_runs_again(): void
    {
        $this->withoutContractChecks();
        $this->post('/failing-charges', [], ['Idempotency-Key' => 'k1'])->assertStatus(500);
        $this->post('/failing-charges', [], ['Idempotency-Key' => 'k1'])->assertStatus(500);

        $this->assertSame(2, ChargeController::$charges);
    }

    public function test_keys_belong_to_the_caller_who_sent_them(): void
    {
        $this->actingAs(1)->post('/refunds', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated();
        $this->actingAs(2)->post('/refunds', ['amount' => 500], ['Idempotency-Key' => 'k1'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, ChargeController::$charges);
    }

    public function test_a_required_key_must_be_sent(): void
    {
        $this->actingAs(1)->post('/refunds', ['amount' => 500])
            ->assertInvalid(['Idempotency-Key' => 'Send an Idempotency-Key header, such as a new UUID, with this request.']);
        $this->assertSame(0, ChargeController::$charges);
    }

    public function test_openapi_documents_the_header_and_its_errors_and_the_client_sends_it(): void
    {
        $paths = $this->app()->make(Generator::class)->generate()['paths'];
        $header = fn (array $operation) => array_values(array_filter($operation['parameters'] ?? [], fn ($p) => $p['in'] === 'header'));

        $this->assertSame([false], array_column($header($paths['/charges']['post']), 'required'));
        $this->assertSame([true], array_column($header($paths['/refunds']['post']), 'required'));
        $this->assertSame([], $header($paths['/charges']['get']));
        $this->assertArrayHasKey('409', $paths['/charges']['post']['responses']);

        $client = $this->app()->make(TypeScriptGenerator::class)->generate();
        $this->assertStringContainsString('headers: { "Idempotency-Key"?: string; } = {}', $client);
        $this->assertStringContainsString('headers: { "Idempotency-Key": string; }', $client);
    }
}
