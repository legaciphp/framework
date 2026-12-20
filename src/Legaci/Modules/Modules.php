<?php

namespace Legaci\Modules;

use Legaci\Auth\Gate;
use Legaci\Core\Application;
use Legaci\Events\Events;
use Legaci\Webhooks\Webhooks;
use LogicException;
use Legaci\Schedule\Schedule;

/**
 * The app's domains and their modules, found in
 * domains/<Domain>/<Module>/src/<Module>Module.php. Enabled by
 * ->withModules() in bootstrap/app.php.
 */
final class Modules
{
    /** @var array<string, Module> By name, in name order. */
    private array $modules = [];

    /** @var array<string, Domain> By name, in name order. */
    private array $domains = [];

    /** @var array<string, string> Module name to its domain's name. */
    private array $domainOf = [];

    public function __construct(private string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Find every domain and module, register the modules with the app, and
     * subscribe their listeners and define their abilities.
     */
    public function load(Application $app): void
    {
        $roots = glob($this->directory.'/*/*/src', GLOB_ONLYDIR) ?: [];
        usort($roots, fn (string $a, string $b) => strcmp(basename(dirname($a)), basename(dirname($b))));

        $found = [];

        foreach ($roots as $src) {
            $name = basename(dirname($src));
            $domain = basename(dirname($src, 2));

            if (! is_file("$src/{$name}Module.php")) {
                continue;
            }

            if (isset($this->domainOf[$name])) {
                throw new LogicException("Module [$name] is in both the {$this->domainOf[$name]} and $domain domains. Module names are namespaces, so each must be unique.");
            }

            $this->domainOf[$name] = $domain;
            $found[$name] = $src;
        }

        foreach ($found as $name => $src) {
            $this->domains[$this->domainOf[$name]] ??= $this->domain($app, $this->domainOf[$name]);

            $class = "$name\\{$name}Module";

            if (! class_exists($class)) {
                throw new LogicException($this->unloadable($app, "Module class [$class]", "$name\\", $src));
            }

            /** @var Module $module */
            $module = $app->register($class);
            $this->modules[$name] = $module;
        }

        ksort($this->domains);

        $events = $app->make(Events::class);
        $gate = $app->make(Gate::class);
        $webhooks = $app->make(Webhooks::class);
        $schedule = $app->make(Schedule::class);

        foreach ($this->modules as $module) {
            foreach ($module->listeners() as $event => $listeners) {
                foreach ($listeners as $listener) {
                    $events->listen($event, $listener);
                }
            }

            foreach ($module->abilities() as $ability => $check) {
                $gate->define($ability, $check);
            }

            foreach ($module->webhooks() as $class) {
                $webhooks->define($class);
            }

            foreach ($module->schedule() as $class) {
                $schedule->add($class);
            }
        }
    }

    /**
     * The domain's Domains\<Name>\<Name>Domain class when it has one.
     */
    private function domain(Application $app, string $name): Domain
    {
        if (! is_file("{$this->directory}/$name/{$name}Domain.php")) {
            return new Domain($name);
        }

        /** @var class-string<Domain> $class */
        $class = "Domains\\$name\\{$name}Domain";

        if (! class_exists($class)) {
            throw new LogicException($this->unloadable($app, "Domain class [$class]", 'Domains\\', $this->directory));
        }

        return new $class($name);
    }

    /**
     * Explain why a class didn't load: its namespace isn't mapped in
     * composer.json yet, or it is and the autoloader is out of date.
     */
    private function unloadable(Application $app, string $what, string $namespace, string $directory): string
    {
        $composer = json_decode((string) @file_get_contents($app->basePath('composer.json')), true);
        $mapped = isset($composer['autoload']['psr-4'][$namespace]);
        $path = ltrim(substr($directory, strlen($app->basePath())), '\\/').'/';
        $key = str_replace('\\', '\\\\', $namespace);

        return $mapped
            ? "$what can't be loaded: composer.json maps it, but the autoloader is out of date. Run `composer dump-autoload`."
            : "$what can't be loaded. Add \"$key\": \"$path\" to autoload.psr-4 in composer.json and run `composer dump-autoload`.";
    }

    /**
     * @return array<string, Domain>
     */
    public function domains(): array
    {
        return $this->domains;
    }

    /**
     * The domain a module is in.
     */
    public function domainOf(Module $module): Domain
    {
        return $this->domains[$this->domainOf[$module->name()]];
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
