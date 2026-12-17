<?php

namespace App\Console\Commands;

use Legaci\Console\Command;

class GreetCommand extends Command
{
    protected string $signature = 'greet {name} {--shout}';

    public function handle(): int
    {
        $greeting = "Hello {$this->argument('name')}";
        $this->line($this->option('shout') ? strtoupper($greeting) : $greeting);

        return self::SUCCESS;
    }
}
