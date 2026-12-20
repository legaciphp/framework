<?php

namespace Tests\Feature;

use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Core\Application;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Orders\OrderController;

class OpenApiTest extends TestCase
{
    protected function generate(?string $fieldCase = null): array
    {
        $app = new Application(sys_get_temp_dir().'/legaci-openapi-test');
        config(['app.field_case' => $fieldCase]);

        $router = $app->make(Router::class);
        $router->registerController(OrderController::class);
        $router->get('/posts/{slug?}', fn (string $slug = 'latest'): string => $slug)->where('slug', '[a-z-]+');
        $router->delete('/orders/{id}', fn (int $id): null => null);
        $router->post('/reviews', fn (\Tests\Fixtures\Orders\ReviewInput $review): null => null);
        $router->get('/notes/{id}', fn (int $id): \Tests\Fixtures\Relations\Note => throw new \LogicException('Not called.'));

        // Round-trip through JSON so empty schemas compare as arrays.
        return json_decode(json_encode($app->make(Generator::class)->generate()), true);
    }

    public function test_input_classes_become_request_bodies_and_return_types_become_responses(): void
    {
        $store = $this->generate()['paths']['/orders']['post'];

        $this->assertSame('orders.store', $store['operationId']);
        $this->assertSame('Place an order for one or more items, paid when it ships.', $store['summary']);
        $this->assertSame(['Orders'], $store['tags']);
        $this->assertSame(['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/OrderInput']]]], $store['requestBody']);
        $this->assertSame(['201', '400', '422'], array_map('strval', array_keys($store['responses'])));
        $this->assertSame(['$ref' => '#/components/schemas/OrderOutput'], $store['responses']['201']['content']['application/json']['schema']);
        $this->assertSame(['$ref' => '#/components/schemas/ValidationProblem'], $store['responses']['422']['content']['application/problem+json']['schema']);
    }

    public function test_get_inputs_become_query_parameters_and_path_parameters_are_typed(): void
    {
        $paths = $this->generate()['paths'];

        $this->assertSame([
            ['name' => 'page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            ['name' => 'plan', 'in' => 'query', 'required' => false, 'schema' => ['anyOf' => [['$ref' => '#/components/schemas/Plan'], ['type' => 'null']], 'default' => null]],
        ], $paths['/orders']['get']['parameters']);
        $this->assertArrayNotHasKey('requestBody', $paths['/orders']['get']);

        $this->assertSame(['type' => 'string', 'pattern' => '^(?:[a-z-]+)$'], $paths['/posts/{slug}']['get']['parameters'][0]['schema']);
        $this->assertSame(['type' => 'string'], $paths['/posts/{slug}']['get']['responses']['200']['content']['text/plain']['schema']);
        $this->assertSame(['type' => 'integer'], $paths['/orders/{id}']['delete']['parameters'][0]['schema']);
        $this->assertSame(['204' => ['description' => 'No Content']], $paths['/orders/{id}']['delete']['responses']);
    }

    public function test_schemas_carry_types_rules_defaults_and_requiredness(): void
    {
        $schemas = $this->generate()['components']['schemas'];
        $order = $schemas['OrderInput']['properties'];

        $this->assertSame(['name', 'email', 'address', 'items'], $schemas['OrderInput']['required']);
        $this->assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 50], $order['name']);
        $this->assertSame(['type' => 'string', 'format' => 'email'], $order['email']);
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LineItemInput'], 'minItems' => 1], $order['items']);
        $this->assertSame(['$ref' => '#/components/schemas/Plan', 'default' => 'free'], $order['plan']);
        $this->assertSame(['string', 'null'], $order['note']['type']);
        $this->assertSame('^[A-Z0-9 ]{5,8}$', $schemas['AddressInput']['properties']['postcode']['pattern']);
        $this->assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 99], $schemas['LineItemInput']['properties']['quantity']);
        $this->assertSame(['type' => 'integer', 'enum' => [1, 2]], $schemas['Priority']);

        // #[Required] makes a field with a default required too.
        $this->assertSame(['body', 'rating'], $schemas['ReviewInput']['required']);

        // Output: every public property is always sent; private ones never are.
        $this->assertSame(['id', 'plan', 'placedAt', 'address', 'tags', 'meta'], $schemas['OrderOutput']['required']);
        $this->assertSame(['type' => 'string', 'format' => 'date-time'], $schemas['OrderOutput']['properties']['placedAt']);
    }

    public function test_relations_are_optional_objects_and_lists_of_objects(): void
    {
        $note = $this->generate()['components']['schemas']['Note'];

        // A relation is sent only when the query names it with with().
        $this->assertSame(['id', 'title'], $note['required']);
        $this->assertSame(['anyOf' => [['$ref' => '#/components/schemas/Author'], ['type' => 'null']]], $note['properties']['author']);
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Comment']], $note['properties']['comments']);
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']], $note['properties']['tags']);
    }

    public function test_field_names_follow_the_field_case_setting(): void
    {
        $schemas = $this->generate('snake')['components']['schemas'];

        $this->assertArrayHasKey('deliver_on', $schemas['OrderInput']['properties']);
        $this->assertArrayHasKey('placed_at', $schemas['OrderOutput']['properties']);
    }

    public function test_the_document_is_served_by_route_and_exported_by_command(): void
    {
        $app = require __DIR__.'/../Fixtures/app/bootstrap/app.php';

        $response = $app->make(Kernel::class)->handle(Request::create('/openapi.json'));
        $served = json_decode($response->getContent(), true);

        $console = $app->make(ConsoleKernel::class);
        $this->assertSame(0, $console->call('openapi:export'));
        $exported = json_decode($console->output(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('3.1.0', $served['openapi']);
        $this->assertSame(['note_title'], $served['components']['schemas']['CreateNoteInput']['required']);
        $this->assertSame($exported, $served);
    }
}
