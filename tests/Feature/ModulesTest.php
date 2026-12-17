<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Database\Migrator;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\Modules\BoundaryChecker;
use Legaci\OpenApi\Generator;
use PHPUnit\Framework\TestCase;

/**
 * Boots tests/Fixtures/modular: Accounts (prefix /accounts), Publishing
 * (prefix /publishing, depends on Accounts, listens to its UserRenamed
 * event), and Admin (served only on admin.example.test).
 */
class ModulesTest extends TestCase
{
    protected Application $app;

    protected function setUp(): void
    {
        $this->app = require __DIR__.'/../Fixtures/modular/bootstrap/app.php';
    }

    protected function send(string $method, string $uri, string $host = 'localhost'): array
    {
        $response = $this->app->make(Kernel::class)->handle(Request::create($uri, $method, server: ['HTTP_HOST' => $host]));

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    public function test_each_modules_controllers_are_served_under_its_prefix_and_host(): void
    {
        $this->assertSame([200, ['id' => 7]], $this->send('GET', '/accounts/users/7'));
        $this->assertSame(404, $this->send('GET', '/users/7')[0]);
        $this->assertSame([200, ['id' => 3, 'author' => 'user 1']], $this->send('GET', '/publishing/posts/3'));

        $this->assertSame([200, ['admin' => true]], $this->send('GET', '/dashboard', 'admin.example.test'));
        $this->assertSame(404, $this->send('GET', '/dashboard')[0]);
    }

    public function test_an_event_from_one_module_reaches_another_modules_listener(): void
    {
        $this->assertSame(204, $this->send('POST', '/accounts/users/7/rename/ada')[0]);
        $this->assertSame(204, $this->send('POST', '/accounts/users/8/rename/grace')[0]);

        $this->assertSame([200, ['7:ada', '8:grace']], $this->send('GET', '/publishing/renames'));
    }

    public function test_openapi_tags_operations_with_their_module_and_migrations_include_modules(): void
    {
        $this->app->bootstrap();
        $document = $this->app->make(Generator::class)->generate();

        $this->assertSame(['Accounts'], $document['paths']['/accounts/users/{id}']['get']['tags']);
        $this->assertSame(['Publishing'], $document['paths']['/publishing/posts/{id}']['get']['tags']);

        config(['database' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $this->assertSame(['2026_12_17_000001_create_accounts'], $this->app->make(Migrator::class)->run());
    }

    public function test_the_boundary_check_finds_every_reach_into_another_modules_internals(): void
    {
        $root = realpath(__DIR__.'/../Fixtures/boundaries');
        $problems = (new BoundaryChecker())->check([
            'Shop' => ['path' => "$root/modules/Shop/src", 'dependsOn' => []],
            'Billing' => ['path' => "$root/modules/Billing/src", 'dependsOn' => ['Shop']],
        ], "$root/kernel");

        $this->assertSame([
            "modules/Shop/src/Orders/OrderService.php:6: Shop uses Billing\\Contracts\\Invoices but doesn't list BillingModule in \$dependsOn.",
            "modules/Shop/src/Orders/OrderService.php:8: Shop uses Billing\\Invoices\\InvoiceRepository, which is internal to Billing. Use its Contracts or Events instead.",
            "modules/Shop/src/Orders/OrderService.php:9: Shop uses Billing\\Contracts\\Payments but doesn't list BillingModule in \$dependsOn.",
            "modules/Shop/src/Orders/OrderService.php:21: Shop uses Billing\\Invoices\\Draft, which is internal to Billing. Use its Contracts or Events instead.",
            "modules/Billing/src/Invoices/InvoiceRepository.php:9: Billing uses Shop\\Orders\\SharedHelpers, which is internal to Shop. Use its Contracts or Events instead.",
            "kernel/Money/Money.php:5: kernel/ uses Shop\\Contracts\\Catalog, but kernel/ may not use any module.",
        ], str_replace("$root/", '', $problems));
    }

    public function test_the_boundary_check_finds_dependency_cycles_and_unknown_dependencies(): void
    {
        $problems = (new BoundaryChecker())->check([
            'Shop' => ['path' => '/nonexistent', 'dependsOn' => ['Billing']],
            'Billing' => ['path' => '/nonexistent', 'dependsOn' => ['Shop', 'Ledger']],
        ]);

        $this->assertSame([
            'Billing depends on Ledger, which isn\'t a module.',
            'Modules depend on each other in a cycle: Shop -> Billing -> Shop.',
        ], $problems);
    }

    public function test_an_unloadable_module_says_whether_to_map_it_or_dump_the_autoloader(): void
    {
        $base = sys_get_temp_dir().'/legaci-ghost-'.bin2hex(random_bytes(4));
        mkdir("$base/modules/Ghost/src", 0777, true);
        file_put_contents("$base/modules/Ghost/src/GhostModule.php", "<?php\n\nnamespace Ghost;\n\nfinal class GhostModule extends \\Legaci\\Modules\\Module {}\n");
        $boot = function () use ($base): string {
            try {
                Application::configure($base)->withModules()->create()->bootstrap();
            } catch (\LogicException $e) {
                return $e->getMessage();
            }

            return '';
        };

        $this->assertStringContainsString('Add "Ghost\\\\": "modules/Ghost/src/" to autoload.psr-4', $boot());

        // The legaci tool shows the same error as a console message and fails.
        $console = Application::configure($base)->withModules()->create()->make(\Legaci\Console\Kernel::class);
        $this->assertSame(1, $console->call('list'));
        $this->assertStringContainsString("Module class [Ghost\\GhostModule] can't be loaded.", $console->output());
        $this->assertStringNotContainsString('#0 ', $console->output(), 'No stack trace without -v.');

        file_put_contents("$base/composer.json", json_encode(['autoload' => ['psr-4' => ['Ghost\\' => 'modules/Ghost/src/']]]));
        $this->assertStringContainsString('composer.json maps it, but the autoloader is out of date. Run `composer dump-autoload`.', $boot());
    }
}
