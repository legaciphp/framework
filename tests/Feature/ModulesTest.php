<?php

namespace Tests\Feature;

use Legaci\Auth\Auth;
use Legaci\Auth\Gate;
use Legaci\Core\Application;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Database\Connection;
use Legaci\Database\Migrator;
use Legaci\Http\Kernel;
use Legaci\Http\Request;
use Legaci\Modules\BoundaryChecker;
use Legaci\OpenApi\Generator;
use PHPUnit\Framework\TestCase;

/**
 * Boots tests/Fixtures/modular, three domains with one module each:
 * Identity/Accounts (prefix /accounts), Content/Publishing (domain prefix
 * /content, module prefix /publishing, depends on Accounts, listens to its
 * UserRenamed event), and Backoffice/Admin (the domain is served only on
 * admin.example.test).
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
        $this->assertSame([200, ['id' => 3, 'author' => 'user 1']], $this->send('GET', '/content/publishing/posts/3'));
        $this->assertSame(404, $this->send('GET', '/publishing/posts/3')[0], 'The domain prefix comes first.');

        $this->assertSame([200, ['admin' => true]], $this->send('GET', '/dashboard', 'admin.example.test'));
        $this->assertSame(404, $this->send('GET', '/dashboard')[0]);
    }

    public function test_an_event_from_one_module_reaches_another_modules_listener(): void
    {
        $this->assertSame(204, $this->send('POST', '/accounts/users/7/rename/ada')[0]);
        $this->assertSame(204, $this->send('POST', '/accounts/users/8/rename/grace')[0]);

        $this->assertSame([200, ['7:ada', '8:grace']], $this->send('GET', '/content/publishing/renames'));
    }

    public function test_a_modules_abilities_join_the_gate(): void
    {
        $this->app->bootstrap();
        $this->app->make(Auth::class)->login(1);
        $gate = $this->app->make(Gate::class);

        $this->assertTrue($gate->allows('posts.publish', ['id' => 3]));
        $this->assertFalse($gate->allows('posts.publish', ['id' => 13]));
    }

    public function test_openapi_tags_operations_with_their_module_and_migrations_include_modules(): void
    {
        $this->app->bootstrap();
        $document = $this->app->make(Generator::class)->generate();

        $this->assertSame(['Accounts'], $document['paths']['/accounts/users/{id}']['get']['tags']);
        $this->assertSame(['Publishing'], $document['paths']['/content/publishing/posts/{id}']['get']['tags']);
        $this->assertSame(['post.published'], array_keys($document['webhooks']));

        config(['database' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $this->assertSame(['2026_12_17_000001_create_accounts'], $this->app->make(Migrator::class)->run());
    }

    public function test_db_seed_runs_each_modules_seeders_after_the_modules_it_depends_on(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'legaci-seed-');
        config(['database' => ['driver' => 'sqlite', 'database' => $database]]);
        $console = $this->app->make(ConsoleKernel::class);
        $this->assertSame(0, $console->call('migrate'));
        $seeded = fn () => array_column($this->app->make(Connection::class)->select('select module from seeded'), 'module');

        $this->assertSame(0, $console->call('db:seed'));
        // By name, Admin comes before Publishing; it depends on Publishing, so it seeds after.
        $this->assertSame(['Accounts', 'Publishing', 'Admin'], $seeded());
        $this->assertStringContainsString('Seeded Publishing\Seeders\PublishingSeeder', $console->output());

        $this->assertSame(0, $console->call('db:seed', ['--module' => 'Admin']));
        $this->assertSame(['Accounts', 'Publishing', 'Admin', 'Admin'], $seeded());
        $this->assertSame(1, $console->call('db:seed', ['--module' => 'Nope']));
        unlink($database);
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

    public function test_a_module_may_depend_across_domains_only_when_its_domain_does(): void
    {
        $module = fn (string $domain, array $dependsOn = []) => ['path' => '/nonexistent', 'dependsOn' => $dependsOn, 'domain' => $domain];

        $problems = (new BoundaryChecker())->check([
            'Orders' => $module('Commerce', ['Billing', 'Accounts']),
            'Billing' => $module('Commerce'),
            'Accounts' => $module('Identity'),
            'Posts' => $module('Content', ['Orders']),
        ], null, ['Commerce' => ['Identity'], 'Identity' => [], 'Content' => ['Marketing']]);

        $this->assertSame([
            'The Content domain depends on Marketing, which isn\'t a domain.',
            'Posts depends on Orders, but the Content domain doesn\'t list the Commerce domain in $dependsOn.',
        ], $problems);

        $this->assertSame(
            ['Domains depend on each other in a cycle: Commerce -> Identity -> Commerce.'],
            (new BoundaryChecker())->check([], null, ['Commerce' => ['Identity'], 'Identity' => ['Commerce']]),
        );
    }

    public function test_the_fixture_app_respects_its_domain_boundaries(): void
    {
        $console = $this->app->make(\Legaci\Console\Kernel::class);

        $this->assertSame(0, $console->call('modules:check'), $console->output());
    }

    public function test_module_names_must_be_unique_across_domains(): void
    {
        $base = sys_get_temp_dir().'/legaci-twins-'.bin2hex(random_bytes(4));

        foreach (['Commerce', 'Identity'] as $domain) {
            mkdir("$base/domains/$domain/Users/src", 0777, true);
            file_put_contents("$base/domains/$domain/Users/src/UsersModule.php", '<?php');
        }

        $this->expectExceptionMessage('Module [Users] is in both the Commerce and Identity domains.');

        Application::configure($base)->withModules()->create()->bootstrap();
    }

    public function test_a_new_module_comes_with_a_test_on_the_apps_test_case_when_it_has_one(): void
    {
        $make = function (string $name, bool $appTestCase): string {
            $base = sys_get_temp_dir().'/legaci-make-'.bin2hex(random_bytes(4));
            mkdir("$base/tests", 0777, true);
            $appTestCase && file_put_contents("$base/tests/TestCase.php", '<?php');
            $console = Application::configure($base)->withModules()->create()->make(\Legaci\Console\Kernel::class);
            $this->assertSame(0, $console->call('make:module', ['name' => $name]), $console->output());
            [$domain, $module] = explode('/', $name);
            $file = "$base/domains/$domain/$module/tests/{$module}Test.php";
            exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file), $lint, $status);
            $this->assertSame(0, $status, implode("\n", $lint));

            return file_get_contents($file);
        };

        $standalone = $make('Commerce/Billing', appTestCase: false);
        $this->assertStringContainsString("namespace Billing\\Tests;\n\nuse Billing\\BillingModule;\nuse Legaci\\Core\\Application;\nuse Legaci\\Modules\\Modules;\nuse Legaci\\Testing\\MakesRequests;\nuse PHPUnit\\Framework\\TestCase;\n", $standalone);
        $this->assertStringContainsString("class BillingTest extends TestCase\n{\n    use MakesRequests;\n", $standalone);
        $this->assertStringContainsString("get('/billing/items'", $standalone);

        $onAppTestCase = $make('Commerce/LineItems', appTestCase: true);
        $this->assertStringContainsString("use Legaci\\Modules\\Modules;\nuse LineItems\\LineItemsModule;\nuse Tests\\TestCase;\n", $onAppTestCase);
        $this->assertStringContainsString("class LineItemsTest extends TestCase\n{\n    public function test_the_module_is_loaded(): void", $onAppTestCase);
        $this->assertStringNotContainsString('MakesRequests', $onAppTestCase);
    }

    public function test_a_new_controller_comes_with_a_test_that_finds_its_route_by_name(): void
    {
        $base = sys_get_temp_dir().'/legaci-make-'.bin2hex(random_bytes(4));
        mkdir($base, 0777, true);
        $console = Application::configure($base)->create()->make(\Legaci\Console\Kernel::class);

        $this->assertSame(0, $console->call('make:controller', ['name' => 'Audits/Deep/AuditLogController']), $console->output());
        $this->assertStringContainsString("#[Get('/audit-log', name: 'audit-log.index')]", file_get_contents("$base/app/Audits/Deep/AuditLogController.php"));

        $file = "$base/tests/Feature/Audits/Deep/AuditLogControllerTest.php";
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file), $lint, $status);
        $this->assertSame(0, $status, implode("\n", $lint));

        $test = file_get_contents($file);
        $this->assertStringContainsString("namespace Tests\\Feature\\Audits\\Deep;", $test);
        $this->assertStringContainsString("return require __DIR__.'/../../../../bootstrap/app.php';", $test);
        $this->assertStringContainsString("\$this->get(\$this->url('audit-log.index'))->assertOk()", $test);

        // A second run leaves the existing test alone.
        file_put_contents($file, '<?php // edited');
        unlink("$base/app/Audits/Deep/AuditLogController.php");
        $this->assertSame(0, $console->call('make:controller', ['name' => 'Audits/Deep/AuditLogController']));
        $this->assertSame('<?php // edited', file_get_contents($file));
    }

    public function test_a_new_factory_names_its_table_and_lands_in_the_tests(): void
    {
        $base = sys_get_temp_dir().'/legaci-make-'.bin2hex(random_bytes(4));
        mkdir($base, 0777, true);
        $console = Application::configure($base)->create()->make(\Legaci\Console\Kernel::class);

        foreach (['Category' => 'categories', 'Box' => 'boxes', 'Key' => 'keys', 'LineItem' => 'line_items', 'Billing/Invoice' => 'invoices'] as $name => $table) {
            $this->assertSame(0, $console->call('make:factory', ['name' => $name]), $console->output());
            $file = "$base/tests/Factories/{$name}Factory.php";
            $this->assertStringContainsString("protected string \$table = '$table';", file_get_contents($file), $name);
        }

        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file), $lint, $status);
        $this->assertSame(0, $status, implode("\n", $lint));
        $this->assertStringContainsString("namespace Tests\\Factories\\Billing;", file_get_contents($file));

        $this->assertSame(0, $console->call('make:factory', ['name' => 'Person', '--table' => 'people']));
        $this->assertStringContainsString("'people'", file_get_contents("$base/tests/Factories/PersonFactory.php"));
        $this->assertSame(1, $console->call('make:factory', ['name' => 'PersonFactory']), 'An existing factory is left alone.');
    }

    public function test_an_unloadable_module_says_whether_to_map_it_or_dump_the_autoloader(): void
    {
        $base = sys_get_temp_dir().'/legaci-ghost-'.bin2hex(random_bytes(4));
        mkdir("$base/domains/Lab/Ghost/src", 0777, true);
        file_put_contents("$base/domains/Lab/Ghost/src/GhostModule.php", "<?php\n\nnamespace Ghost;\n\nfinal class GhostModule extends \\Legaci\\Modules\\Module {}\n");
        $boot = function () use ($base): string {
            try {
                Application::configure($base)->withModules()->create()->bootstrap();
            } catch (\LogicException $e) {
                return $e->getMessage();
            }

            return '';
        };

        $this->assertStringContainsString('Add "Ghost\\\\": "domains/Lab/Ghost/src/" to autoload.psr-4', $boot());

        // The legaci tool shows the same error as a console message and fails.
        $console = Application::configure($base)->withModules()->create()->make(\Legaci\Console\Kernel::class);
        $this->assertSame(1, $console->call('list'));
        $this->assertStringContainsString("Module class [Ghost\\GhostModule] can't be loaded.", $console->output());
        $this->assertStringNotContainsString('#0 ', $console->output(), 'No stack trace without -v.');

        file_put_contents("$base/composer.json", json_encode(['autoload' => ['psr-4' => ['Ghost\\' => 'domains/Lab/Ghost/src/']]]));
        $this->assertStringContainsString('composer.json maps it, but the autoloader is out of date. Run `composer dump-autoload`.', $boot());
    }
}
