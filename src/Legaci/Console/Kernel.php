<?php

namespace Legaci\Console;

use Closure;
use Legaci\Console\Commands\MakeControllerCommand;
use Legaci\Console\Commands\RouteListCommand;
use Legaci\Console\Commands\ServeCommand;
use Legaci\Foundation\Application;
use ReflectionClass;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs Artisan-style commands on Symfony Console. Commands come from the
 * framework, from app/Console/Commands (discovered automatically), and from
 * closures in routes/console.php.
 */
class Kernel
{
    protected ?ConsoleApplication $console = null;

    /** @var list<SymfonyCommand> */
    protected array $pending = [];

    protected string $lastOutput = '';

    protected array $builtIn = [
        ServeCommand::class,
        RouteListCommand::class,
        MakeControllerCommand::class,
    ];

    public function __construct(protected Application $app)
    {
    }

    public function handle(InputInterface $input, ?OutputInterface $output = null): int
    {
        $this->app->bootstrap();

        return $this->getConsole()->run($input, $output);
    }

    /**
     * Run a command by name and capture its output, readable with output().
     */
    public function call(string $command, array $parameters = []): int
    {
        $output = new BufferedOutput();
        $status = $this->handle(new ArrayInput(['command' => $command, ...$parameters]), $output);
        $this->lastOutput = $output->fetch();

        return $status;
    }

    public function output(): string
    {
        return $this->lastOutput;
    }

    public function command(string $signature, Closure $callback): ClosureCommand
    {
        $command = new ClosureCommand($signature, $callback);
        $this->add($command);

        return $command;
    }

    public function add(SymfonyCommand $command): void
    {
        if ($command instanceof Command) {
            $command->setLegaci($this->app);
        }

        $this->console ? $this->console->addCommand($command) : $this->pending[] = $command;
    }

    /**
     * Load a file of closure commands, such as routes/console.php.
     */
    public function load(string $file): void
    {
        (static fn () => require $file)();
    }

    protected function getConsole(): ConsoleApplication
    {
        if ($this->console !== null) {
            return $this->console;
        }

        $this->console = new ConsoleApplication('Legaci Framework', Application::VERSION);
        $this->console->setAutoExit(false);
        $this->console->setCatchExceptions(! $this->app->runningUnitTests());

        foreach ([...$this->builtIn, ...$this->discoverCommands()] as $class) {
            $this->add($this->app->make($class));
        }

        foreach ($this->pending as $command) {
            $this->console->addCommand($command);
        }

        $this->pending = [];

        return $this->console;
    }

    /**
     * @return list<class-string<SymfonyCommand>>
     */
    protected function discoverCommands(): array
    {
        $commands = [];

        foreach (glob($this->app->path('Console/Commands/*.php')) ?: [] as $file) {
            $class = 'App\\Console\\Commands\\'.basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, SymfonyCommand::class) && (new ReflectionClass($class))->isInstantiable()) {
                $commands[] = $class;
            }
        }

        return $commands;
    }
}
