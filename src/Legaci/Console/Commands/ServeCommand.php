<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;

class ServeCommand extends Command
{
    protected string $signature = 'serve {--host=127.0.0.1 : The host address} {--port=8000 : The port}';

    protected string $description = 'Serve the application on the PHP development server';

    public function handle(): int
    {
        $address = $this->option('host').':'.$this->option('port');
        $this->info("Server running on [http://$address]. Press Ctrl+C to stop.");

        passthru(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-S', $address, '-t', $this->app->publicPath(), dirname(__DIR__, 2).'/Foundation/resources/server.php',
        ])), $status);

        return $status;
    }
}
