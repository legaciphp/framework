<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class MakeControllerCommand extends Command
{
    protected string $signature = 'make:controller {name : The feature folder and class, such as Users/UserController}';

    protected string $description = 'Create a new controller in a feature folder';

    public function handle(): int
    {
        $name = trim(str_replace('\\', '/', $this->argument('name')), '/');

        if (! str_ends_with($name, 'Controller')) {
            $name .= 'Controller';
        }

        $path = $this->app->path("$name.php");

        if (file_exists($path)) {
            $this->error("Controller [$path] already exists.");

            return self::FAILURE;
        }

        $namespace = rtrim('App\\'.str_replace('/', '\\', dirname($name) === '.' ? '' : dirname($name)), '\\');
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
