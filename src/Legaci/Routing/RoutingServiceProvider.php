<?php

namespace Legaci\Routing;

use Legaci\Http\Cors;
use Legaci\Http\FieldNames;
use Legaci\Http\Json;
use Legaci\Http\Middleware;
use Legaci\Http\Request;
use Legaci\Support\ServiceProvider;
use Legaci\Validation\Validator;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

class RoutingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Router::class);
        $this->app->singleton(ApiVersions::class);
        // The version of the route this request matched.
        $this->app->scoped(ApiVersion::class, fn ($app) => new ApiVersion(
            $app->make(Request::class)->route()?->getVersion() ?? throw new \LogicException('Only an action of a versioned route can type-hint ApiVersion.'),
            $app->make(ApiVersions::class)->all(),
        ));
        $this->app->alias(Router::class, 'router');
        $this->app->singleton(Middleware::class);
        // Stateless apart from per-class caches, so one instance serves every request.
        $this->app->singleton(Validator::class);
        $this->app->singleton(Json::class);
        $this->app->singleton(Cors::class);
        $this->app->singleton(FieldNames::class, fn ($app) => new FieldNames($app->make('config')->get('app.field_case')));
        $this->app->alias(Request::class, SymfonyRequest::class);
        $this->app->alias(Request::class, 'request');
    }
}
