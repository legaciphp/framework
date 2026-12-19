<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Modules\Modules;

class MakeModuleCommand extends Command
{
    protected string $signature = 'make:module {name : The domain and module, such as Commerce/Billing}';

    protected string $description = 'Create a module in a domain in domains/, add its namespace to composer.json, and reload the autoloader';

    public function handle(): int
    {
        $parts = array_map(fn (string $part) => ucfirst(preg_replace('/[^A-Za-z0-9]/', '', $part)), explode('/', str_replace('\\', '/', $this->argument('name'))));

        if (count($parts) !== 2 || in_array('', $parts, true)) {
            $this->error('Name the domain and the module, such as Commerce/Billing.');

            return self::FAILURE;
        }

        [$domain, $name] = $parts;
        $existing = $this->app->bound(Modules::class) ? $this->app->make(Modules::class)->get($name) : null;
        $root = $this->app->basePath("domains/$domain/$name");

        if ($existing !== null || is_dir($root)) {
            $this->error('Module ['.($existing?->path() ?? $root).'] already exists. Module names are namespaces, so each must be unique across domains.');

            return self::FAILURE;
        }

        foreach (['src/Contracts', 'src/Events', 'database/migrations'] as $folder) {
            mkdir("$root/$folder", 0755, true);
            file_put_contents("$root/$folder/.gitkeep", '');
        }

        mkdir("$root/tests", 0755, true);

        $prefix = '/'.strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $name));

        file_put_contents("$root/src/{$name}Module.php", <<<PHP
            <?php

            namespace $name;

            use Legaci\Modules\Module;

            final class {$name}Module extends Module
            {
                protected string \$prefix = '$prefix';

                /** Modules whose Contracts this one uses. */
                protected array \$dependsOn = [];

                /** Events from any module, to invokable listener classes. */
                protected array \$listen = [];

                public function register(): void
                {
                    //
                }
            }

            PHP);

        file_put_contents("$root/tests/{$name}Test.php", $this->exampleTest($name, $prefix));

        $this->addToAutoload($domain, $name);

        // Without this, the next command can't load the new module class.
        $this->info("Module [$root] created successfully.");

        if (! $this->dumpAutoload()) {
            $this->comment('Run `composer dump-autoload` to load it: Composer could not be run from here.');
        }

        return self::SUCCESS;
    }

    /**
     * A first test for the module, on the app's Tests\TestCase when it has
     * one, as the starter does, or else on MakesRequests directly.
     */
    protected function exampleTest(string $name, string $prefix): string
    {
        $uses = ["$name\\{$name}Module", 'Legaci\\Modules\\Modules'];
        $setup = '';

        if (is_file($this->app->basePath('tests/TestCase.php'))) {
            $uses[] = 'Tests\\TestCase';
        } else {
            array_push($uses, 'Legaci\\Core\\Application', 'Legaci\\Testing\\MakesRequests', 'PHPUnit\\Framework\\TestCase');
            $setup = <<<'PHP'
                    use MakesRequests;

                    protected function createApplication(): Application
                    {
                        return require __DIR__.'/../../../../bootstrap/app.php';
                    }


                PHP;
        }

        sort($uses);
        $imports = implode("\n", array_map(fn (string $class) => "use $class;", $uses));

        return <<<PHP
            <?php

            namespace $name\\Tests;

            $imports

            /**
             * Tests for the $name module. Send requests to its routes and assert on
             * the responses; every response is also checked against the OpenAPI
             * document. For example, once it serves items:
             *
             *     \$this->actingAs(1)->get('$prefix/items', ['page' => 2])->assertOk()->assertJsonPath('meta.current_page', 2);
             *     \$this->actingAs(1)->post('$prefix/items', ['name' => ''])->assertInvalid(['name']);
             */
            class {$name}Test extends TestCase
            {
            {$setup}    public function test_the_module_is_loaded(): void
                {
                    \$this->app()->bootstrap();

                    \$this->assertInstanceOf({$name}Module::class, \$this->app()->make(Modules::class)->get('$name'));
                }
            }

            PHP;
    }

    /**
     * Regenerate Composer's autoloader with the new namespace. A plain dump,
     * not an authoritative class map, so classes added later load too.
     */
    protected function dumpAutoload(): bool
    {
        if (! is_dir($this->app->basePath('vendor/composer'))) {
            return false;
        }

        $composer = is_file($phar = $this->app->basePath('composer.phar'))
            ? escapeshellarg(PHP_BINARY).' '.escapeshellarg($phar)
            : 'composer';

        exec($composer.' dump-autoload --quiet --no-interaction --working-dir='.escapeshellarg($this->app->basePath()).' 2>&1', $output, $status);

        return $status === 0;
    }

    protected function addToAutoload(string $domain, string $name): void
    {
        $path = $this->app->basePath('composer.json');

        if (! is_file($path)) {
            return;
        }

        $composer = json_decode(file_get_contents($path), true);
        $composer['autoload']['psr-4']["$name\\"] = "domains/$domain/$name/src/";
        $composer['autoload-dev']['psr-4']["$name\\Tests\\"] = "domains/$domain/$name/tests/";

        file_put_contents($path, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
}
