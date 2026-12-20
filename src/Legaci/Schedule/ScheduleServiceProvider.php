<?php

namespace Legaci\Schedule;

use Legaci\Cache\PruneCache;
use Legaci\Support\ServiceProvider;

class ScheduleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Schedule::class, function ($app) {
            $schedule = new Schedule($app);
            $schedule->add(PruneCache::class);

            return $schedule;
        });
    }
}
