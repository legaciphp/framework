<?php

namespace Legaci\Console\Commands;

use Legaci\Auth\Tokens;
use Legaci\Console\Command;

class TokenCreateCommand extends Command
{
    protected string $signature = 'token:create {user : The user ID} {--name=default : A label for the token}';

    protected string $description = 'Issue an API token for a user and print it once';

    public function handle(Tokens $tokens): int
    {
        $this->line($tokens->issue($this->argument('user'), (string) $this->option('name')));

        return self::SUCCESS;
    }
}
