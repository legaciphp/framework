<?php

namespace Legaci\Webhooks;

use Legaci\Support\ServiceProvider;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WebhooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One client per worker, so connections to the same receiver are reused.
        $this->app->singleton(HttpClientInterface::class, fn () => HttpClient::create());
        $this->app->singleton(Webhooks::class);
    }
}
