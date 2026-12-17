<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class MakeModuleCommand extends Command
{
    protected string $signature = 'make:module {name : The module name, such as Billing}';

    protected string $description = 'Create a module in modules/ and add its namespace to composer.json';

    public function handle(): int
    {
        $name = ucfirst(preg_replace('/[^A-Za-z0-9]/', '', $this->argument('name')));
        $root = $this->app->basePath("modules/$name");

        if ($name === '' || is_dir($root)) {
            $this->error($name === '' ? 'Give the module a name, such as Billing.' : "Module [$root] already exists.");

            return self::FAILURE;
        }

        foreach (['src/Contracts', 'src/Events', 'database/migrations', 'tests'] as $folder) {
            mkdir("$root/$folder", 0755, true);
            file_put_contents("$root/$folder/.gitkeep", '');
        }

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

        $this->addToAutoload($name);
        $this->info("Module [$root] created successfully. Run `composer dump-autoload` to load it.");

        return self::SUCCESS;
    }

    protected function addToAutoload(string $name): void
    {
        $path = $this->app->basePath('composer.json');

        if (! is_file($path)) {
            return;
        }

        $composer = json_decode(file_get_contents($path), true);
        $composer['autoload']['psr-4']["$name\\"] = "modules/$name/src/";
        $composer['autoload-dev']['psr-4']["$name\\Tests\\"] = "modules/$name/tests/";

        file_put_contents($path, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
}
