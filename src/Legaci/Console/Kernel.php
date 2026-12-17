<?php

namespace Legaci\Console;

use Legaci\Console\Commands\MakeControllerCommand;
use Legaci\Console\Commands\MakeMigrationCommand;
use Legaci\Console\Commands\MakeModuleCommand;
use Legaci\Console\Commands\MigrateCommand;
use Legaci\Console\Commands\ModulesCheckCommand;
use Legaci\Console\Commands\OpenApiExportCommand;
use Legaci\Console\Commands\OptimizeClearCommand;
use Legaci\Console\Commands\OptimizeCommand;
use Legaci\Console\Commands\RouteListCommand;
use Legaci\Console\Commands\SdkTypeScriptCommand;
use Legaci\Console\Commands\ServeCommand;
use Legaci\Console\Commands\TokenCreateCommand;
use Legaci\Core\Application;
use Legaci\Modules\Modules;
use ReflectionClass;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the `legaci` command-line tool on Symfony Console. Commands come from
 * the framework, from app/Console/Commands and each module's
 * src/Console/Commands (discovered automatically), and from service
 * providers that call add().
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
        OpenApiExportCommand::class,
        OptimizeCommand::class,
        OptimizeClearCommand::class,
        SdkTypeScriptCommand::class,
        MigrateCommand::class,
        MakeMigrationCommand::class,
        TokenCreateCommand::class,
        MakeModuleCommand::class,
        ModulesCheckCommand::class,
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

    public function add(SymfonyCommand $command): void
    {
        if ($command instanceof Command) {
            $command->setLegaci($this->app);
        }

        $this->console ? $this->console->addCommand($command) : $this->pending[] = $command;
    }

    protected function getConsole(): ConsoleApplication
    {
        if ($this->console !== null) {
            return $this->console;
        }

        $this->console = new ConsoleApplication('Legaci', Application::VERSION);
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

        $folders = [[$this->app->path('Console/Commands'), 'App']];

        foreach ($this->app->bound(Modules::class) ? $this->app->make(Modules::class)->all() : [] as $module) {
            $folders[] = [$module->path('src/Console/Commands'), $module->namespace()];
        }

        foreach ($folders as [$folder, $namespace]) {
            foreach (glob($folder.'/*.php') ?: [] as $file) {
                $class = $namespace.'\\Console\\Commands\\'.basename($file, '.php');

                if (class_exists($class) && is_subclass_of($class, SymfonyCommand::class) && (new ReflectionClass($class))->isInstantiable()) {
                    $commands[] = $class;
                }
            }
        }

        return $commands;
    }
}
