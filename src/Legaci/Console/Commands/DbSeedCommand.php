<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Database\Connection;
use Legaci\Modules\Module;
use Legaci\Modules\Modules;

/**
 * Runs the seeders each module lists in $seeders, a module after the
 * modules it depends on, so a seeder can use the rows theirs made. Each
 * seeder's run() gets its dependencies injected and runs in a transaction.
 */
class DbSeedCommand extends Command
{
    protected string $signature = 'db:seed {--module= : Run only this module\'s seeders}';

    protected string $description = 'Fill the database with each module\'s development data';

    public function handle(Connection $db): int
    {
        $modules = $this->app->bound(Modules::class) ? $this->app->make(Modules::class)->all() : [];

        if (($name = $this->option('module')) !== null) {
            if (! isset($modules[$name])) {
                $this->error("No module named [$name].");

                return self::FAILURE;
            }

            $modules = [$name => $modules[$name]];
        }

        $seeded = 0;

        foreach ($this->inDependencyOrder($modules) as $module) {
            foreach ($module->seeders() as $seeder) {
                $db->transaction(fn () => $this->app->call([$seeder, 'run']));
                $this->line("Seeded <info>$seeder</info>");
                $seeded++;
            }
        }

        $this->info($seeded === 0 ? 'No module lists any $seeders.' : sprintf('Ran %d seeder%s.', $seeded, $seeded === 1 ? '' : 's'));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, Module>  $modules
     * @return list<Module>
     */
    private function inDependencyOrder(array $modules): array
    {
        $byClass = [];

        foreach ($modules as $module) {
            $byClass[$module::class] = $module;
        }

        $ordered = [];
        $visiting = [];
        $visit = function (Module $module) use (&$visit, &$ordered, &$visiting, $byClass): void {
            if (isset($ordered[$module::class]) || isset($visiting[$module::class])) {
                return;
            }

            $visiting[$module::class] = true;

            foreach ($module->dependsOn() as $class) {
                isset($byClass[$class]) && $visit($byClass[$class]);
            }

            $ordered[$module::class] = $module;
        };

        array_map($visit, $modules);

        return array_values($ordered);
    }
}
