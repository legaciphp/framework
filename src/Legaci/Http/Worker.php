<?php

namespace Legaci\Http;

use Legaci\Core\Application;
use RuntimeException;

/**
 * Serves requests from one booted application in a FrankenPHP worker. The
 * app boots on the first request and stays in memory; the HTTP kernel
 * clears each request's state when it finishes.
 */
final class Worker
{
    /**
     * @param  int  $maxRequests  Restart the worker after this many requests,
     *                            to contain slow memory leaks. 0 means never.
     */
    public function __construct(private Application $app, private int $maxRequests = 0)
    {
    }

    /**
     * True when this script runs as a FrankenPHP worker.
     */
    public static function detected(): bool
    {
        return function_exists('frankenphp_handle_request') && ! empty($_SERVER['FRANKENPHP_WORKER']);
    }

    public function run(): void
    {
        if (! function_exists('frankenphp_handle_request')) {
            throw new RuntimeException('Worker mode needs FrankenPHP.');
        }

        $handler = fn () => $this->app->handleRequest(Request::capture());

        for ($handled = 0; $this->maxRequests === 0 || $handled < $this->maxRequests; $handled++) {
            $keepRunning = \frankenphp_handle_request($handler);

            gc_collect_cycles();

            if (! $keepRunning) {
                break;
            }
        }
    }
}
