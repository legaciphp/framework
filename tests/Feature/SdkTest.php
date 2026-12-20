<?php

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Orders\OrderController;

class SdkTest extends TestCase
{
    protected function generate(?string $fieldCase = null): string
    {
        $app = new Application(sys_get_temp_dir().'/legaci-sdk-test');
        config(['app.field_case' => $fieldCase]);

        $router = $app->make(Router::class);
        $router->registerController(OrderController::class);
        $router->delete('/orders/{id}', fn (int $id): null => null);
        $router->get('/files/{path}/`raw`', fn (string $path): string => $path)->name('files.raw');
        $router->get('/orders/{id}/updates', #[ListOf(\Tests\Fixtures\Orders\OrderOutput::class)] function (int $id): \Generator {
            yield [];
        })->name('orders.updates');

        return $app->make(TypeScriptGenerator::class)->generate();
    }

    public function test_schemas_become_types_with_required_and_optional_fields(): void
    {
        $code = $this->generate('snake');

        $this->assertStringContainsString(<<<'TS'
            export interface OrderInput {
              name: string;
              email: string;
              address: AddressInput;
              items: LineItemInput[];
              plan?: Plan;
              note?: string | null;
              gift?: boolean;
              deliver_on?: Date | string | null;
              flags?: Priority[];
            }
            TS, $code);
        $this->assertStringContainsString('export type Plan = "free" | "pro";', $code);
        $this->assertStringContainsString('export type Priority = 1 | 2;', $code);
        $this->assertStringContainsString('  placed_at: Date;', $code);
        // Only output date-times are revived; schemas without dates are left out.
        $this->assertStringContainsString('const shapes: { readonly [schema: string]: Shape } = {"OrderOutput":{"fields":{"placed_at":"date"}}};', $code);
    }

    public function test_operations_become_typed_client_methods(): void
    {
        $code = $this->generate();

        // A stream is an async generator of typed events, with their dates revived like any response's.
        $this->assertStringContainsString(
            "  async *ordersUpdates(id: number): AsyncGenerator<ServerSentEvent<OrderOutput>> {\n    yield* this.#stream<OrderOutput>('GET', `/orders/\${encodeURIComponent(String(id))}/updates`, {}, {\"ref\":\"OrderOutput\"});",
            $code,
        );

        $this->assertStringContainsString(
            "  async ordersStore(body: OrderInput): Promise<OrderOutput> {\n    return this.#send<OrderOutput>('POST', `/orders`, { body }, {\"ref\":\"OrderOutput\"});",
            $code,
        );
        $this->assertStringContainsString(
            "  async orderSearch(query: { page?: number; plan?: Plan | null; } = {}): Promise<unknown> {\n    return this.#send<unknown>('GET', `/orders`, { query });",
            $code,
        );
        $this->assertStringContainsString(
            "  async deleteOrdersId(id: number): Promise<void> {\n    return this.#send<void>('DELETE', `/orders/\${encodeURIComponent(String(id))}`);",
            $code,
        );
        // Backticks in a path are escaped inside the template literal.
        $this->assertStringContainsString("`/files/\${encodeURIComponent(String(path))}/\\`raw\\``", $code);
    }

    public function test_the_command_writes_the_client_to_a_file(): void
    {
        $path = sys_get_temp_dir().'/legaci-sdk-'.uniqid().'/client.ts';
        $console = (require __DIR__.'/../Fixtures/app/bootstrap/app.php')->make(ConsoleKernel::class);

        $this->assertSame(0, $console->call('sdk:typescript', ['--output' => $path]));
        $this->assertStringContainsString('async noteStore(body: CreateNoteInput): Promise<CreateNoteInput>', file_get_contents($path));

        unlink($path);
        rmdir(dirname($path));
    }
}
