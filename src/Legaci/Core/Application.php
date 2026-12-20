<?php

namespace Legaci\Core;

use Legaci\Auth\AuthServiceProvider;
use Legaci\Cache\CacheServiceProvider;
use Legaci\Log\LogServiceProvider;
use Legaci\Mail\MailServiceProvider;
use Legaci\Queue\QueueServiceProvider;
use Legaci\Redis\RedisServiceProvider;
use Legaci\Storage\StorageServiceProvider;
use Legaci\Tenancy\TenancyServiceProvider;
use Legaci\Config\Repository;
use Legaci\Database\DatabaseServiceProvider;
use Legaci\Events\Events;
use Legaci\Modules\Modules;
use Psr\EventDispatcher\EventDispatcherInterface;
use Legaci\Console\Kernel as ConsoleKernel;
use Legaci\Container\Container;
use Legaci\Container\Resettable;
use Legaci\Telemetry\Telemetry;
use Legaci\Health\Health;
use Legaci\Http\Kernel as HttpKernel;
use Legaci\Http\Request;
use Legaci\Routing\RoutingServiceProvider;
use Legaci\Support\ServiceProvider;
use Legaci\Webhooks\WebhooksServiceProvider;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Dotenv\Dotenv;
use Legaci\Schedule\ScheduleServiceProvider;

/**
 * @phpstan-consistent-constructor
 */
class Application extends Container
{
    public const VERSION = '0.12.0';

    protected string $basePath;

    /** @var array<class-string, ServiceProvider> */
    protected array $providers = [];

    protected bool $booted = false;

    protected bool $bootstrapped = false;

    /** Config as it was once the app booted, restored after each request. */
    protected ?array $bootedConfig = null;

    /** PHP's timezone and locale once the app booted, restored after each request. */
    protected ?string $bootedTimezone = null;

    protected string|false $bootedLocale = false;

    /** @var list<callable> */
    protected array $bootedCallbacks = [];

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '\/');

        static::setInstance($this);
        $this->instance(self::class, $this);
        foreach (['app', Container::class, ContainerInterface::class, static::class] as $alias) {
            if ($alias !== self::class) {
                $this->alias(self::class, $alias);
            }
        }

        $this->instance(Repository::class, new Repository());
        $this->alias(Repository::class, 'config');
        $this->singleton(HttpKernel::class);
        $this->singleton(ConsoleKernel::class);
        $this->singleton(Events::class);
        $this->alias(Events::class, EventDispatcherInterface::class);
        $this->singleton(Telemetry::class, fn () => new Telemetry());
        $this->singleton(Health::class);

        $this->register(RoutingServiceProvider::class);
        $this->register(DatabaseServiceProvider::class);
        $this->register(AuthServiceProvider::class);
        $this->register(TenancyServiceProvider::class);
        $this->register(LogServiceProvider::class);
        $this->register(RedisServiceProvider::class);
        $this->register(CacheServiceProvider::class);
        $this->register(StorageServiceProvider::class);
        $this->register(QueueServiceProvider::class);
        $this->register(MailServiceProvider::class);
        $this->register(WebhooksServiceProvider::class);
        $this->register(ScheduleServiceProvider::class);
    }

    /**
     * Start configuring an application:
     * Application::configure(dirname(__DIR__))->withRouting(...)->create().
     */
    public static function configure(string $basePath): ApplicationBuilder
    {
        return new ApplicationBuilder(new static($basePath));
    }

    /**
     * Load .env and config files, register configured providers and
     * modules, and boot.
     */
    public function bootstrap(): void
    {
        if ($this->bootstrapped) {
            return;
        }

        $this->bootstrapped = true;

        if (is_file($env = $this->basePath('.env'))) {
            (new Dotenv())->usePutenv(false)->load($env);
        }

        $config = $this->make('config');
        foreach (glob($this->configPath('*.php')) ?: [] as $file) {
            $config->set(basename($file, '.php'), require $file);
        }

        date_default_timezone_set($config->get('app.timezone', 'UTC'));

        if (is_file($providers = $this->bootstrapPath('providers.php'))) {
            foreach (require $providers as $provider) {
                $this->register($provider);
            }
        }

        if ($this->bound(Modules::class)) {
            $this->make(Modules::class)->load($this);
        }

        $this->boot();

        $this->bootedConfig = $config->all();
        $this->bootedTimezone = date_default_timezone_get();
        $this->bootedLocale = setlocale(LC_ALL, '0');
    }

    /**
     * Undo what one request left behind, so a long-running worker serves
     * the next request from the state the app booted with: reset Resettable
     * services, forget scoped instances and the request, and restore config,
     * the timezone, and the locale changed at runtime.
     */
    public function flushRequestState(): void
    {
        foreach ($this->instances as $instance) {
            if ($instance instanceof Resettable) {
                $instance->reset();
            }
        }

        $this->forgetScopedInstances();
        $this->forgetInstance(Request::class);

        // Restore in place: services that hold the repository see it too.
        if ($this->bootedConfig !== null) {
            $this->make(Repository::class)->replace($this->bootedConfig);
        }

        if ($this->bootedTimezone !== null && date_default_timezone_get() !== $this->bootedTimezone) {
            date_default_timezone_set($this->bootedTimezone);
        }

        // The locale is per process, not per thread, so under FrankenPHP's
        // threads this only limits how long a change lasts; see the README.
        if ($this->bootedLocale !== false && setlocale(LC_ALL, '0') !== $this->bootedLocale) {
            setlocale(LC_ALL, $this->bootedLocale);
        }
    }

    /**
     * @param  ServiceProvider|class-string  $provider
     */
    public function register(ServiceProvider|string $provider): ServiceProvider
    {
        $class = is_string($provider) ? $provider : $provider::class;

        if (isset($this->providers[$class])) {
            return $this->providers[$class];
        }

        /** @var ServiceProvider $provider A class name passed here names a provider */
        $provider = is_string($provider) ? new $provider($this) : $provider;
        $provider->register();
        $this->providers[$class] = $provider;

        if ($this->booted) {
            $this->bootProvider($provider);
        }

        return $provider;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        foreach ($this->providers as $provider) {
            $this->bootProvider($provider);
        }

        $this->booted = true;

        foreach ($this->bootedCallbacks as $callback) {
            $this->call($callback);
        }
    }

    /**
     * Run a callback after every provider has booted, or now if they have.
     */
    public function booted(callable $callback): void
    {
        $this->booted ? $this->call($callback) : $this->bootedCallbacks[] = $callback;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    protected function bootProvider(ServiceProvider $provider): void
    {
        if (method_exists($provider, 'boot')) {
            $this->call([$provider, 'boot']);
        }
    }

    public function handleRequest(Request $request): void
    {
        $this->make(HttpKernel::class)->handle($request)->send();
    }

    public function handleCommand(InputInterface $input): int
    {
        return $this->make(ConsoleKernel::class)->handle($input);
    }

    public function environment(string ...$environments): string|bool
    {
        $env = $this->make('config')->get('app.env', 'production');

        return $environments === [] ? $env : in_array($env, $environments, true);
    }

    public function runningInConsole(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    public function runningUnitTests(): bool
    {
        return (bool) $this->environment('testing');
    }

    public function basePath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath, $path);
    }

    public function path(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('app'), $path);
    }

    public function bootstrapPath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('bootstrap'), $path);
    }

    /**
     * The route cache written by `legaci optimize`.
     */
    public function routeCachePath(): string
    {
        return $this->bootstrapPath('cache/routes.php');
    }

    public function configPath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('config'), $path);
    }

    public function publicPath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('public'), $path);
    }

    public function resourcePath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('resources'), $path);
    }

    public function storagePath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('storage'), $path);
    }

    protected function joinPaths(string $base, string $path): string
    {
        return $path === '' ? $base : $base.DIRECTORY_SEPARATOR.ltrim($path, '\/');
    }
}
