<?php

namespace Legaci\Console;

use Closure;

/**
 * A command defined in routes/console.php:
 * Artisan::command('greet {name}', function (string $name) { $this->info("Hi $name"); }).
 */
class ClosureCommand extends Command
{
    public function __construct(string $signature, protected Closure $callback)
    {
        $this->signature = $signature;

        parent::__construct();
    }

    public function purpose(string $description): static
    {
        $this->setDescription($description);

        return $this;
    }

    public function handle(): mixed
    {
        return $this->app->call(
            $this->callback->bindTo($this, $this),
            array_merge($this->input->getOptions(), $this->input->getArguments()),
        );
    }
}
