<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Modules\Modules;

class MakeControllerCommand extends Command
{
    use ScaffoldsTests;

    protected string $signature = 'make:controller {name : The feature folder and class, such as Users/UserController, or Billing/Invoices/InvoiceController in the Billing module}';

    protected string $description = 'Create a new controller in a feature folder, with a test for its route';

    public function handle(): int
    {
        $name = trim(str_replace('\\', '/', $this->argument('name')), '/');

        if (! str_ends_with($name, 'Controller')) {
            $name .= 'Controller';
        }

        // A first segment that names a module puts the controller in that module.
        $module = strstr($name, '/', true);

        $found = $module === false || ! $this->app->bound(Modules::class) ? null : $this->app->make(Modules::class)->get($module);

        if ($found !== null) {
            $name = substr($name, strlen($module) + 1);
            $path = $found->path("src/$name.php");
            $root = $module;
        } else {
            $path = $this->app->path("$name.php");
            $root = 'App';
        }

        if (file_exists($path)) {
            $this->error("Controller [$path] already exists.");

            return self::FAILURE;
        }

        $namespace = rtrim($root.'\\'.str_replace('/', '\\', dirname($name) === '.' ? '' : dirname($name)), '\\');
        $class = basename($name);
        $uri = '/'.strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', substr($class, 0, -strlen('Controller'))));
        $route = substr($uri, 1).'.index';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, <<<PHP
            <?php

            namespace $namespace;

            use Legaci\Routing\Attributes\Get;

            final class $class
            {
                #[Get('$uri', name: '$route')]
                public function index(): array
                {
                    return [];
                }
            }

            PHP);

        $this->info("Controller [$path] created successfully.");

        // The test sits in the module's tests/, or the app's tests/Feature/, in the same feature folder.
        $folder = dirname($name) === '.' ? '' : dirname($name);
        $testRoot = $found !== null ? $found->path('tests') : $this->app->basePath('tests/Feature');
        $testNamespace = rtrim(($found !== null ? "$module\\Tests" : 'Tests\\Feature').'\\'.str_replace('/', '\\', $folder), '\\');
        $test = rtrim("$testRoot/$folder", '/')."/{$class}Test.php";

        if (file_exists($test)) {
            $this->comment("Test [$test] already exists, so it was left as it is.");

            return self::SUCCESS;
        }

        if (! is_dir(dirname($test))) {
            mkdir(dirname($test), 0755, true);
        }

        file_put_contents($test, $this->testClass($test, $testNamespace, "{$class}Test", [], <<<TEXT
            Tests for {$class}'s routes. Send requests and assert on the
            responses; every response is also checked against the OpenAPI
            document. \$this->url() finds a route by name, with its prefixes.
            TEXT, <<<PHP
                public function test_index_answers_with_a_list(): void
                {
                    \$this->get(\$this->url('$route'))->assertOk()->assertJsonCount(0);
                }
            PHP));

        $this->info("Test [$test] created successfully.");

        return self::SUCCESS;
    }
}
