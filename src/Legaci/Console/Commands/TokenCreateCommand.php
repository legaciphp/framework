<?php

namespace Legaci\Console\Commands;

use Legaci\Auth\Jwt;
use Legaci\Auth\Tokens;
use Legaci\Console\Command;

class TokenCreateCommand extends Command
{
    protected string $signature = 'token:create {user : The user ID} {--name=default : A label for a database token}';

    protected string $description = 'Issue an API token for a user, of the kind config(\'auth.tokens\') picks, and print it once';

    public function handle(): int
    {
        $this->line(config('auth.tokens', 'database') === 'jwt'
            ? $this->app->make(Jwt::class)->issue($this->argument('user'))
            : $this->app->make(Tokens::class)->issue($this->argument('user'), (string) $this->option('name')));

        return self::SUCCESS;
    }
}
