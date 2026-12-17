<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class MakeControllerCommand extends Command
{
    protected string $signature = 'make:controller {name : The controller class, such as UserController or Admin/UserController}';

    protected string $description = 'Create a new controller class';

    public function handle(): int
    {
        $name = trim(str_replace('\\', '/', $this->argument('name')), '/');
        $path = $this->app->path("Http/Controllers/$name.php");

        if (file_exists($path)) {
            $this->error("Controller [$path] already exists.");

            return self::FAILURE;
        }

        $subdirectory = dirname($name) === '.' ? '' : '\\'.str_replace('/', '\\', dirname($name));
        $namespace = 'App\\Http\\Controllers'.$subdirectory;
        $imports = ($subdirectory === '' ? '' : "use App\\Http\\Controllers\\Controller;\n").'use Legaci\\Http\\Request;';
        $class = basename($name);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, <<<PHP
            <?php

            namespace $namespace;

            $imports

            class $class extends Controller
            {
                public function index(Request \$request)
                {
                    //
                }
            }

            PHP);

        $this->info("Controller [$path] created successfully.");

        return self::SUCCESS;
    }
}
