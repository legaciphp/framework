<?php

use Legaci\Core\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withModules()
    ->withRouting(openapi: '/openapi.json')
    ->create();
