<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\OpenApi\Generator;
use Legaci\Pagination\Page;
use Legaci\Pagination\PageInput;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\ListOf;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

final class TaskRow
{
    public function __construct(public int $id, public string $taskTitle)
    {
    }
}

final class TaskController
{
    #[Get('/tasks', name: 'tasks.index')]
    #[ListOf(TaskRow::class)]
    public function index(PageInput $page): Page
    {
        $tasks = array_map(fn (int $n) => new TaskRow($n, "Task $n"), range(1, 5));

        return Page::of(array_slice($tasks, ($page->page - 1) * $page->perPage, $page->perPage), count($tasks), $page->page, $page->perPage);
    }

    #[Get('/tags', name: 'tags.index')]
    #[ListOf('string')]
    public function tags(): array
    {
        return ['urgent', 'later'];
    }
}

class PaginationTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-pagination-test');
        config(['app.field_case' => 'snake']);
        $app->make(Router::class)->registerController(TaskController::class);

        return $app;
    }

    public function test_a_page_answers_with_its_items_and_where_it_sits(): void
    {
        $this->get('/tasks', ['page' => 2, 'per_page' => 2])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJson([
                'data' => [['id' => 3, 'task_title' => 'Task 3'], ['id' => 4, 'task_title' => 'Task 4']],
                'meta' => ['current_page' => 2, 'last_page' => 3, 'per_page' => 2, 'total' => 5, 'from' => 3, 'to' => 4],
            ]);

        $this->get('/tasks')->assertJsonPath('meta.per_page', 15)->assertJsonCount(5, 'data');
        $this->get('/tasks', ['page' => 0, 'per_page' => 101])->assertInvalid(['page', 'per_page' => 'Must be at most 100.']);
    }

    public function test_openapi_and_the_client_type_each_kind_of_page(): void
    {
        $document = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true);
        $schemas = $document['components']['schemas'];
        $operation = $document['paths']['/tasks']['get'];

        $this->assertSame(['$ref' => '#/components/schemas/TaskRowPage'], $operation['responses']['200']['content']['application/json']['schema']);
        $this->assertSame(['page', 'per_page'], array_column($operation['parameters'], 'name'));
        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskRow']],
                'meta' => ['$ref' => '#/components/schemas/PageMeta'],
            ],
            'required' => ['data', 'meta'],
        ], $schemas['TaskRowPage']);
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total', 'from', 'to'], array_keys($schemas['PageMeta']['properties']));
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $document['paths']['/tags']['get']['responses']['200']['content']['application/json']['schema']);

        $client = $this->app()->make(TypeScriptGenerator::class)->generate();
        $this->assertStringContainsString("export interface TaskRowPage {\n  data: TaskRow[];\n  meta: PageMeta;\n}", $client);
        $this->assertStringContainsString('async tasksIndex(query: { page?: number; per_page?: number; } = {}): Promise<TaskRowPage>', $client);
        $this->assertStringContainsString('async tagsIndex(): Promise<string[]>', $client);
    }

    public function test_a_failed_assertion_shows_the_request_and_the_response_body(): void
    {
        try {
            $this->get('/tasks', ['per_page' => 0])->assertOk();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('Expected status 200 but got 422.', $e->getMessage());
            $this->assertStringContainsString('GET /tasks?per_page=0 answered 422:', $e->getMessage());
            $this->assertStringContainsString('"per_page":["Must be at least 1."]', $e->getMessage());

            return;
        }

        $this->fail('assertOk() should fail on a 422.');
    }
}
