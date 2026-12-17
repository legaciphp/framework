<?php

namespace Legaci\Modules;

use Legaci\Core\Application;
use Legaci\Events\Events;
use LogicException;

/**
 * The app's modules, found in modules/<Name>/src/<Name>Module.php. Enabled
 * by ->withModules() in bootstrap/app.php.
 */
final class Modules
{
    /** @var array<string, Module> By name, in name order. */
    private array $modules = [];

    public function __construct(private string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Find every module, register it with the app, and subscribe its listeners.
     */
    public function load(Application $app): void
    {
        $roots = glob($this->directory.'/*/src', GLOB_ONLYDIR) ?: [];
        sort($roots);

        foreach ($roots as $src) {
            $name = basename(dirname($src));

            if (! is_file("$src/{$name}Module.php")) {
                continue;
            }

            $class = "$name\\{$name}Module";

            if (! class_exists($class)) {
                throw new LogicException($this->unloadable($app, $class, $name, $src));
            }

            $this->modules[$name] = $app->register($class);
        }

        $events = $app->make(Events::class);

        foreach ($this->modules as $module) {
            foreach ($module->listeners() as $event => $listeners) {
                foreach ($listeners as $listener) {
                    $events->listen($event, $listener);
                }
            }
        }
    }

    /**
     * Explain why a module class didn't load: its namespace isn't mapped in
     * composer.json yet, or it is and the autoloader is out of date.
     */
    private function unloadable(Application $app, string $class, string $name, string $src): string
    {
        $composer = json_decode((string) @file_get_contents($app->basePath('composer.json')), true);
        $mapped = isset($composer['autoload']['psr-4']["$name\\"]);
        $path = ltrim(substr($src, strlen($app->basePath())), '\\/').'/';

        return $mapped
            ? "Module class [$class] can't be loaded: composer.json maps it, but the autoloader is out of date. Run `composer dump-autoload`."
            : "Module class [$class] can't be loaded. Add \"$name\\\\\": \"$path\" to autoload.psr-4 in composer.json and run `composer dump-autoload`.";
    }

    /**
     * @return array<string, Module>
     */
    public function all(): array
    {
        return $this->modules;
    }

    public function get(string $name): ?Module
    {
        return $this->modules[$name] ?? null;
    }

    /**
     * The module a class belongs to, by namespace.
     */
    public function owning(string $class): ?Module
    {
        $module = $this->modules[strstr($class, '\\', true) ?: ''] ?? null;

        return $module !== null && str_starts_with($class, $module->namespace().'\\') ? $module : null;
    }
}
