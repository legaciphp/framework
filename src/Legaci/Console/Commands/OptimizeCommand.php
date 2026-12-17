<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Container\Container;
use Legaci\Routing\Router;

class OptimizeCommand extends Command
{
    protected string $signature = 'optimize';

    protected string $description = 'Cache discovered controllers and compiled routes for faster requests';

    public function handle(): int
    {
        $path = $this->app->routeCachePath();

        if (is_file($path)) {
            unlink($path);
        }

        // Boot a fresh copy of the app, so the cache is built from the code
        // on disk and never from an older cache this process loaded.
        $fresh = require $this->app->basePath('bootstrap/app.php');

        try {
            $fresh->bootstrap();
            $router = $fresh->make(Router::class);
            $cache = $router->cache();
        } finally {
            Container::setInstance($this->app);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        // Write then rename, so a running server never reads half a file.
        $temporary = $path.'.'.getmypid().'.tmp';
        file_put_contents($temporary, "<?php\n\nreturn ".var_export($cache, true).";\n");
        rename($temporary, $path);

        $this->info(sprintf('Cached %d routes in [%s].', count($router->getRoutes()), $path));

        return self::SUCCESS;
    }
}
