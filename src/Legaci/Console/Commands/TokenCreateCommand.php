<?php

namespace Legaci\Console\Commands;

use Legaci\Auth\Identity;
use Legaci\Auth\Jwt;
use Legaci\Auth\Tokens;
use Legaci\Console\Command;

class TokenCreateCommand extends Command
{
    protected string $signature = 'token:create {user : The user ID} {--name=default : A label for a database token} {--scopes= : What the token may do, such as "notes:read notes:write"; everything when left out}';

    protected string $description = 'Issue an API token for a user, of the kind config(\'auth.tokens\') picks, and print it once';

    public function handle(): int
    {
        // Space- or comma-separated, so either reads naturally on a command line.
        $scopes = $this->option('scopes') === null ? ['*'] : Identity::parseScopes(str_replace(',', ' ', (string) $this->option('scopes')));

        $this->line(config('auth.tokens', 'database') === 'jwt'
            ? $this->app->make(Jwt::class)->issue($this->argument('user'), scopes: $scopes)
            : $this->app->make(Tokens::class)->issue($this->argument('user'), (string) $this->option('name'), $scopes));

        return self::SUCCESS;
    }
}
