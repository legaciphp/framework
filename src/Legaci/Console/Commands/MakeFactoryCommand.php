<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Http\FieldNames;
use Legaci\Modules\Modules;

class MakeFactoryCommand extends Command
{
    protected string $signature = 'make:factory {name : What a row is, such as Note, or Billing/Invoice in the Billing module} {--table= : The table, if not the name in snake case with an "s", such as invoices}';

    protected string $description = 'Create a test factory that inserts rows into a table';

    public function handle(): int
    {
        $name = trim(str_replace('\\', '/', $this->argument('name')), '/');
        $name = str_ends_with($name, 'Factory') ? substr($name, 0, -strlen('Factory')) : $name;

        // A first segment that names a module puts the factory in that module's tests.
        $module = strstr($name, '/', true);
        $found = $module === false || ! $this->app->bound(Modules::class) ? null : $this->app->make(Modules::class)->get($module);

        if ($found !== null) {
            $name = substr($name, strlen($module) + 1);
            $path = $found->path("tests/Factories/{$name}Factory.php");
            $root = "$module\\Tests\\Factories";
        } else {
            $path = $this->app->basePath("tests/Factories/{$name}Factory.php");
            $root = 'Tests\\Factories';
        }

        if (file_exists($path)) {
            $this->error("Factory [$path] already exists.");

            return self::FAILURE;
        }

        $namespace = rtrim($root.'\\'.str_replace('/', '\\', dirname($name) === '.' ? '' : dirname($name)), '\\');
        $class = basename($name);
        $snake = FieldNames::snake($class);
        $table = $this->option('table') ?: match (true) {
            (bool) preg_match('/[^aeiou]y$/', $snake) => substr($snake, 0, -1).'ies',
            (bool) preg_match('/(s|x|z|ch|sh)$/', $snake) => $snake.'es',
            default => $snake.'s',
        };

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, <<<PHP
            <?php

            namespace $namespace;

            use Legaci\Testing\Factory;

            /**
             * Inserts $table rows for tests: \$this->factory({$class}Factory::class)->create().
             */
            final class {$class}Factory extends Factory
            {
                protected string \$table = '$table';

                protected function definition(int \$n): array
                {
                    return [
                        // Every column a new row needs, such as:
                        // 'name' => "$class \$n",
                        // 'user_id' => fn () => \$this->factory(UserFactory::class)->create()['id'],
                    ];
                }
            }

            PHP);

        $this->info("Factory [$path] created successfully.");

        return self::SUCCESS;
    }
}
