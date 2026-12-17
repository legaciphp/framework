<?php

use Legaci\Core\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        controllers: __DIR__.'/../app',
        routes: __DIR__.'/../routes/api.php',
        health: '/up',
        prefix: 'v1',
        openapi: '/openapi.json',
    )
    ->create();
