<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Modules\BoundaryChecker;
use Legaci\Modules\Module;
use Legaci\Modules\Modules;

class ModulesCheckCommand extends Command
{
    protected string $signature = 'modules:check';

    protected string $description = 'Check that modules use each other only through their Contracts and Events';

    public function handle(BoundaryChecker $checker): int
    {
        $modules = $this->app->bound(Modules::class) ? $this->app->make(Modules::class)->all() : [];

        $problems = $checker->check(array_map(fn (Module $module) => [
            'path' => $module->path('src'),
            'dependsOn' => array_map(fn (string $class) => strstr($class, '\\', true) ?: $class, $module->dependsOn()),
        ], $modules), $this->app->basePath('kernel'));

        foreach ($problems as $problem) {
            $this->error(str_replace($this->app->basePath().DIRECTORY_SEPARATOR, '', $problem));
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info(count($modules) === 1 ? 'The module respects its boundaries.' : sprintf('%d modules respect their boundaries.', count($modules)));

        return self::SUCCESS;
    }
}
