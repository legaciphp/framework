<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Modules\BoundaryChecker;
use Legaci\Modules\Domain;
use Legaci\Modules\Module;
use Legaci\Modules\Modules;

class ModulesCheckCommand extends Command
{
    protected string $signature = 'modules:check';

    protected string $description = 'Check that modules use each other only through their Contracts and Events, and only across domains their domain depends on';

    public function handle(BoundaryChecker $checker): int
    {
        $loaded = $this->app->bound(Modules::class) ? $this->app->make(Modules::class) : null;
        $modules = $loaded?->all() ?? [];

        $problems = $checker->check(array_map(fn (Module $module) => [
            'path' => $module->path('src'),
            'dependsOn' => array_map(fn (string $class) => strstr($class, '\\', true) ?: $class, $module->dependsOn()),
            'domain' => $loaded->domainOf($module)->name(),
        ], $modules), $this->app->basePath('kernel'), array_map(fn (Domain $domain) => $domain->dependsOn(), $loaded?->domains() ?? []));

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
