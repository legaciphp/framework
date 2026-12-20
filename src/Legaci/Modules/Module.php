<?php

namespace Legaci\Modules;

use Legaci\Support\ServiceProvider;
use ReflectionClass;

/**
 * Declares a module: one class at domains/<Domain>/<Name>/src/<Name>Module.php,
 * in namespace <Name>. Its controllers are discovered under src/ and served
 * under its domain's prefix and then $prefix (and only on $host, or its
 * domain's host, when set); register() binds its services.
 *
 *     final class PublishingModule extends Module
 *     {
 *         protected string $prefix = '/publishing';
 *
 *         protected array $dependsOn = [AccountsModule::class];
 *
 *         protected array $listen = [UserDeleted::class => [RemoveTheirPosts::class]];
 *
 *         protected array $abilities = ['posts.publish' => [PostAbilities::class, 'publish']];
 *     }
 *
 * Other modules may use only its Contracts\ classes, and only after listing
 * it in $dependsOn, and its Events\ classes, which need no dependency. A
 * module in another domain may depend on it only when that domain lists
 * this module's domain in its own $dependsOn.
 */
abstract class Module extends ServiceProvider
{
    /** URI prefix for the module's routes, such as "/billing". */
    protected string $prefix = '';

    /** Serve the module's routes only on this host, such as "admin.example.com". */
    protected ?string $host = null;

    /** @var list<string> Middleware for every route in the module. */
    protected array $middleware = [];

    /** @var list<class-string<Module>> Modules whose Contracts this one uses. */
    protected array $dependsOn = [];

    /** @var array<class-string, list<class-string>> Events to invokable listener classes. */
    protected array $listen = [];

    /** @var array<string, class-string|array{class-string, string}> Abilities to their checks; see Legaci\Auth\Gate. */
    protected array $abilities = [];

    /** @var list<class-string> #[Scheduled] tasks, run by `legaci schedule:run`. */
    protected array $schedule = [];

    /** @var list<class-string> #[Webhook] payload classes the module sends, for the OpenAPI document. */
    protected array $webhooks = [];

    /** @var list<class-string> Classes whose run() fills tables with data for development, for `legaci db:seed`. */
    protected array $seeders = [];

    private ?string $root = null;

    /**
     * "Publishing" for Publishing\PublishingModule.
     */
    public function name(): string
    {
        return substr((string) strrchr('\\'.static::class, '\\'), 1, -strlen('Module'));
    }

    public function namespace(): string
    {
        return substr(static::class, 0, (int) strrpos(static::class, '\\'));
    }

    /**
     * A path inside the module's folder, such as path('database/migrations').
     */
    public function path(string $path = ''): string
    {
        $this->root ??= dirname((string) (new ReflectionClass($this))->getFileName(), 2);

        return $path === '' ? $this->root : $this->root.'/'.ltrim($path, '\/');
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function host(): ?string
    {
        return $this->host;
    }

    public function middleware(): array
    {
        return $this->middleware;
    }

    /**
     * @return list<class-string<Module>>
     */
    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    /**
     * @return array<class-string, list<class-string>>
     */
    public function listeners(): array
    {
        return $this->listen;
    }

    /**
     * @return array<string, class-string|array{class-string, string}>
     */
    public function abilities(): array
    {
        return $this->abilities;
    }

    /**
     * @return list<class-string>
     */
    public function schedule(): array
    {
        return $this->schedule;
    }

    /**
     * @return list<class-string>
     */
    public function webhooks(): array
    {
        return $this->webhooks;
    }

    /**
     * @return list<class-string>
     */
    public function seeders(): array
    {
        return $this->seeders;
    }
}
