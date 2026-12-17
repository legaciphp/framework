<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Modules\Modules;

class MakeControllerCommand extends Command
{
    protected string $signature = 'make:controller {name : The feature folder and class, such as Users/UserController, or Billing/Invoices/InvoiceController in the Billing module}';

    protected string $description = 'Create a new controller in a feature folder';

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
        $uri = '/'.strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', substr($class, 0, -strlen('Controller'))));

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, <<<PHP
            <?php

            namespace $namespace;

            use Legaci\Routing\Attributes\Get;

            final class $class
            {
                #[Get('$uri')]
                public function index(): array
                {
                    return [];
                }
            }

            PHP);

        $this->info("Controller [$path] created successfully.");

        return self::SUCCESS;
    }
}
