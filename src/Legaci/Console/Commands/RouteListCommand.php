<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Routing\Router;

class RouteListCommand extends Command
{
    protected string $signature = 'route:list';

    protected string $description = 'List all registered routes';

    public function handle(Router $router): int
    {
        $rows = array_map(fn ($route) => [
            implode('|', $route->methods),
            $route->uri,
            $route->getName() ?? '',
            $route->getActionName(),
            implode(', ', $route->getMiddleware()),
        ], $router->getRoutes());

        $this->table(['Method', 'URI', 'Name', 'Action', 'Middleware'], $rows);

        return self::SUCCESS;
    }
}
