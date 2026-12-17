<?php

namespace Legaci\Routing;

use Legaci\Http\FieldNames;
use Legaci\Http\Middleware;
use Legaci\Http\Request;
use Legaci\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

class RoutingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Router::class);
        $this->app->alias(Router::class, 'router');
        $this->app->singleton(Middleware::class);
        $this->app->singleton(FieldNames::class, fn ($app) => new FieldNames($app->make('config')->get('app.field_case')));
        $this->app->alias(Request::class, SymfonyRequest::class);
        $this->app->alias(Request::class, 'request');
    }
}
